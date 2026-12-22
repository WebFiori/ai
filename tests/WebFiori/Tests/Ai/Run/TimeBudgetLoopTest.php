<?php

namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\Cancellation\CancellationTokenSource;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Exception\OperationCancelledException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunStats;
use WebFiori\Ai\Run\RunTimeScope;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\InputAwareToolInterface;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Ai\Usage;

/**
 * The soft stop of the tool loop when the time budget is spent (ADR-0067 section 3, #238).
 *
 * The tests use a clock that the tools move, so none of them depends on real time.
 */
class TimeBudgetLoopTest extends TestCase {
    private float $now = 0.0;
    /** @var array<int, array{0: string, 1: array}> */
    private array $events = [];
    /** @var array<int, array{0: string, 1: string, 2: array}> */
    private array $logs = [];

    public function testSpentBudgetSkipsTheRemainingToolsAndAsksOnceMoreWithoutTools(): void {
        $ran = [];
        [$client, $http] = $this->client([
            $this->toolCalls([['c1', 'slow'], ['c2', 'other'], ['c3', 'other']], 'Let me check.', 100, 10),
            $this->text('Here is what I know.', 200, 20),
        ]);
        $tools = [$this->advancing('slow', 11.0, $ran), $this->recording('other', $ran)];

        $response = $client->chat([new Message('user', 'Hi')], $this->options($tools, 10.0));

        $this->assertSame(['slow'], $ran, 'the tools after the spent budget did not run');
        $this->assertCount(2, $http->getRequests());
        $final = $this->body($http, 1);
        $this->assertArrayNotHasKey('tools', $final, 'the final request has no tools');
        $results = array_slice($final['messages'], 2);
        $this->assertSame(['c1', 'c2', 'c3'], array_column($results, 'tool_call_id'));
        $this->assertSame('slow done', $results[0]['content']);
        $this->assertSame('The time limit of 10 seconds was reached, so this tool was not run.', $results[1]['content']);
        $this->assertSame($results[1]['content'], $results[2]['content']);

        $this->assertSame('Here is what I know.', $response->getMessage()->getContent());
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
        $this->assertEquals(new Usage(300, 30), $response->getUsage());
        $this->assertFalse($response->hasToolCalls());
    }

    public function testASpentBudgetAfterTheLastToolStillGivesTheModelAFinalRequest(): void {
        $ran = [];
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'slow']], '', 1, 1), $this->text('Done.', 1, 1)]);

        $response = $client->chat([new Message('user', 'Hi')], $this->options([$this->advancing('slow', 11.0, $ran)], 10.0));

        $this->assertCount(2, $http->getRequests());
        $this->assertArrayNotHasKey('tools', $this->body($http, 1));
        $this->assertSame('slow done', $this->body($http, 1)['messages'][2]['content'], 'no tool was skipped');
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
        $this->assertSame('time_limit', ChatResponse::FINISH_TIME_LIMIT);
    }

    public function testTheLoopIsUnchangedWhileTimeIsLeft(): void {
        $ran = [];
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'slow']], '', 1, 1), $this->text('Done.', 1, 1)]);

        $response = $client->chat([new Message('user', 'Hi')], $this->options([$this->advancing('slow', 5.0, $ran)], 10.0));

        $this->assertArrayHasKey('tools', $this->body($http, 1), 'the second request still offers the tools');
        $this->assertSame('stop', $response->getFinishReason());
        $this->assertSame([], $this->eventsOf(Status::TIME_LIMIT_REACHED));
    }

    public function testAnAnswerThatArrivesAfterTheDeadlineIsNotCutShort(): void {
        [$client] = $this->client([$this->text('Plain answer.', 1, 1)]);
        $emitter = new CallbackStatusEmitter(function (string $status): void {
            if ($status === Status::SENDING_REQUEST) {
                $this->now = 100.0;
            }
        });
        $client->setStatusEmitter($emitter);

        $response = $client->chat([new Message('user', 'Hi')], $this->options([$this->plain('x')], 10.0, $emitter));

        $this->assertSame('stop', $response->getFinishReason(), 'nothing was skipped, so the provider reason stays');
        $this->assertSame([], $this->eventsOf(Status::TIME_LIMIT_REACHED));
    }

    public function testTheEventsReportTheSpentBudget(): void {
        $ran = [];
        [$client] = $this->client([$this->toolCalls([['c1', 'slow'], ['c2', 'other'], ['c3', 'other']], '', 1, 1), $this->text('x', 1, 1)]);

        $client->chat([new Message('user', 'Hi')], $this->options([$this->advancing('slow', 12.5, $ran), $this->recording('other', $ran)], 10.0));

        $order = array_column($this->events, 0);
        $this->assertLessThan(array_search(Status::TOOL_FAILED, $order, true), array_search(Status::TIME_LIMIT_REACHED, $order, true), 'reported when the first call is skipped');
        $reached = $this->eventsOf(Status::TIME_LIMIT_REACHED);
        $this->assertCount(1, $reached, 'once per run');
        $this->assertSame(10.0, $reached[0]['limit_seconds']);
        $this->assertSame(12.5, $reached[0]['used_seconds']);
        $this->assertSame('call', $reached[0]['scope']);

        $failed = $this->eventsOf(Status::TOOL_FAILED);
        $this->assertCount(2, $failed);
        $this->assertSame(Status::TOOL_ERROR_TIME_LIMIT, $failed[0]['error_type']);
        $this->assertSame('time_limit', Status::TOOL_ERROR_TIME_LIMIT);
        $this->assertSame('c2', $failed[0]['tool_call_id']);
        $this->assertSame(0, $failed[0]['duration_ms']);
        $this->assertCount(1, $this->eventsOf(Status::FINAL_SYNTHESIS));
        $this->assertCount(1, $this->eventsOf(Status::TOOL_EXECUTING), 'only the call that ran started; skipped calls never did');

        $completed = $this->eventsOf(Status::COMPLETED);
        $this->assertTrue($completed[0]['time_limit']);
    }

    public function testTheScopeIsReportedInTheEvent(): void {
        $ran = [];
        [$client] = $this->client([$this->toolCalls([['c1', 'slow']], '', 1, 1), $this->text('x', 1, 1)]);

        $client->chat([new Message('user', 'Hi')], $this->options([$this->advancing('slow', 12.0, $ran)], 10.0, null, RunTimeScope::RUN));

        $this->assertSame('run', $this->eventsOf(Status::TIME_LIMIT_REACHED)[0]['scope']);
    }

    public function testTheScopeOptionReachesTheEvent(): void {
        $slow = new Tool('slow', 'slow', ['type' => 'object', 'properties' => new \stdClass()], function (): string {
            usleep(5000);

            return 'x';
        });
        [$client] = $this->client([$this->toolCalls([['c1', 'slow']], '', 1, 1), $this->text('x', 1, 1)]);

        $client->chat([new Message('user', 'Hi')], [
            ChatOption::TOOLS => [$slow],
            ChatOption::AUTO_EXECUTE_TOOLS => true,
            ChatOption::RUN_TIME_LIMIT => 0.001,
            ChatOption::RUN_TIME_SCOPE => RunTimeScope::RUN,
        ]);

        $this->assertSame('run', $this->eventsOf(Status::TIME_LIMIT_REACHED)[0]['scope']);
    }

    public function testACompletedRunWithoutTimeStopsDoesNotCarryTheFlag(): void {
        [$client] = $this->client([$this->text('x', 1, 1)]);

        $client->chat([new Message('user', 'Hi')], $this->options([$this->plain('x')], 10.0));

        $this->assertArrayNotHasKey('time_limit', $this->eventsOf(Status::COMPLETED)[0]);
    }

    public function testAFailingFinalRequestReturnsTheTextSoFar(): void {
        $ran = [];
        $http = new FakeHttpClient();
        $http->addResponse($this->toolCalls([['c1', 'slow']], 'I was checking.', 100, 10));
        $http->addException(new \RuntimeException('connection reset'));
        [$client] = $this->client([], $http);

        $response = $client->chat([new Message('user', 'Hi')], $this->options([$this->advancing('slow', 11.0, $ran)], 10.0));

        $this->assertStringStartsWith('req_', $response->getRequestId());
        $this->assertSame('I was checking.', $response->getMessage()->getContent());
        $this->assertFalse($response->hasToolCalls(), 'the unanswered tool calls are dropped');
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
        $this->assertEquals(new Usage(100, 10), $response->getUsage());
        $warning = array_values(array_filter($this->logs, fn ($l) => $l[0] === 'warning'));
        $this->assertSame('The final request after the time limit failed, returning the text so far', $warning[0][1]);
        $this->assertSame('connection reset', $warning[0][2]['error']);
    }

    public function testACancelledRunNeverMakesAFinalRequest(): void {
        $source = new CancellationTokenSource();
        $http = new FakeHttpClient();
        $http->addResponse($this->toolCalls([['c1', 'cancel']], '', 1, 1));
        $http->addResponse($this->text('never', 1, 1));
        [$client] = $this->client([], $http);
        $cancelling = new Tool('cancel', 'cancel', ['type' => 'object', 'properties' => new \stdClass()], function () use ($source): string {
            $this->now = 50.0;
            $source->cancel();

            return 'x';
        });

        try {
            $client->chat([new Message('user', 'Hi')], $this->options([$cancelling], 10.0, null, null, $source->getToken()));
            $this->fail('expected OperationCancelledException');
        } catch (OperationCancelledException $e) {
            $this->assertCount(1, $http->getRequests());
        }
    }

    public function testACancellationDuringTheFinalRequestIsNotSwallowed(): void {
        $ran = [];
        $http = new FakeHttpClient();
        $http->addResponse($this->toolCalls([['c1', 'slow']], '', 1, 1));
        $http->addException(new OperationCancelledException());
        [$client] = $this->client([], $http);

        $this->expectException(OperationCancelledException::class);

        $client->chat([new Message('user', 'Hi')], $this->options([$this->advancing('slow', 11.0, $ran)], 10.0));
    }

    public function testANestedRunWithASpentBudgetReturnsItsTextWithoutARequest(): void {
        $ran = [];
        $stats = new RunStats(null, null, 10.0, 0.0, fn (): float => $this->now);
        $root = RunContext::root(null, $stats);
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'slow'], ['c2', 'other']], 'Partial finding.', 100, 10), $this->text('never', 1, 1)]);

        $response = $client->chat([new Message('user', 'Hi')], [
            ChatOption::TOOLS => [$this->advancing('slow', 11.0, $ran), $this->recording('other', $ran)],
            ChatOption::AUTO_EXECUTE_TOOLS => true,
            ChatOption::RUN_CONTEXT => $root->child('agent'),
        ]);

        $this->assertCount(1, $http->getRequests(), 'a nested run makes no final request');
        $this->assertSame(['slow'], $ran);
        $this->assertSame('Partial finding.', $response->getMessage()->getContent());
        $this->assertFalse($response->hasToolCalls());
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
        $this->assertCount(0, $this->eventsOf(Status::FINAL_SYNTHESIS));
    }

    public function testAnsweredCallsStillRunWhenTheBudgetIsSpent(): void {
        $order = [];
        $tool = new class ($order) implements InputAwareToolInterface {
            public function __construct(private array &$order) {
            }

            public function execute(array $arguments): string|ToolResponse {
                return ToolResponse::needsInput('Sure?');
            }

            public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
                $this->order[] = $run->getToolCallId();
                usleep(5000);

                return "handled {$run->getToolCallId()}";
            }

            public function getDescription(): string {
                return 'ask';
            }

            public function getName(): string {
                return 'ask';
            }

            public function getParameters(): array {
                return ['type' => 'object', 'properties' => new \stdClass()];
            }
        };
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'ask'], ['c2', 'ask']], '', 1, 1), $this->text('ok', 1, 1)]);
        $paused = $client->chat([new Message('user', 'Hi')], $this->options([$tool], null))->getPausedRun();

        // A real budget of 1 ms: the first answered call takes 5 ms.
        $client->resume($paused, ['c1' => 'yes', 'c2' => 'yes'], $this->options([$tool], null) + [ChatOption::RUN_TIME_LIMIT => 0.001]);

        $this->assertSame(['c1', 'c2'], $order, 'the second answer is run although the first one spent the budget');
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function eventsOf(string $status): array {
        return array_values(array_map(fn ($e) => $e[1], array_filter($this->events, fn ($e) => $e[0] === $status)));
    }

    private function advancing(string $name, float $to, array &$ran): Tool {
        return new Tool($name, $name, ['type' => 'object', 'properties' => new \stdClass()], function () use ($name, $to, &$ran): string {
            $ran[] = $name;
            $this->now = $to;

            return "$name done";
        });
    }

    private function recording(string $name, array &$ran): Tool {
        return new Tool($name, $name, ['type' => 'object', 'properties' => new \stdClass()], function () use ($name, &$ran): string {
            $ran[] = $name;

            return "$name done";
        });
    }

    private function plain(string $name): Tool {
        return new Tool($name, $name, ['type' => 'object', 'properties' => new \stdClass()], fn (): string => 'x');
    }

    /**
     * The options of a call whose clock is $this->now. The top-level context is
     * passed in, so the budget does not depend on real time.
     */
    private function options(array $tools, ?float $limit, ?CallbackStatusEmitter $sink = null, ?RunTimeScope $scope = null, $token = null): array {
        $this->now = 0.0;
        $options = [ChatOption::TOOLS => $tools, ChatOption::AUTO_EXECUTE_TOOLS => true];

        if ($limit !== null) {
            $options[ChatOption::RUN_CONTEXT] = RunContext::root(
                $token,
                new RunStats(null, null, $limit, 0.0, fn (): float => $this->now, $scope ?? RunTimeScope::CALL),
                $sink
            );
        }

        if ($token !== null) {
            $options[ChatOption::CANCELLATION_TOKEN] = $token;
        }

        return $options;
    }

    private function body(FakeHttpClient $http, int $i): array {
        return json_decode($http->getRequests()[$i]->getBody(), true);
    }

    private function client(array $responses, ?FakeHttpClient $http = null): array {
        $http ??= new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }
        $this->events = [];
        $this->logs = [];
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context): void {
            $this->events[] = [$status, $context];
        }));
        $client->setLogCallback(function (string $level, string $message, array $context): void {
            $this->logs[] = [$level, $message, $context];
        });

        return [$client, $http];
    }

    private function text(string $text, int $prompt, int $completion): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion],
        ]));
    }

    private function toolCalls(array $calls, string $content, int $prompt, int $completion): HttpResponse {
        $toolCalls = array_map(fn (array $c): array => ['id' => $c[0], 'type' => 'function', 'function' => ['name' => $c[1], 'arguments' => '{}']], $calls);

        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content, 'tool_calls' => $toolCalls], 'finish_reason' => 'tool_calls']],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion],
        ]));
    }
}
