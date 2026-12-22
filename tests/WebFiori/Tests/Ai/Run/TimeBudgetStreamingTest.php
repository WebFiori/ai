<?php

namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\Cancellation\CancellationTokenSource;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Exception\StreamingException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpRequest;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\Anthropic\AnthropicClient;
use WebFiori\Ai\Provider\Anthropic\AnthropicClientConfig;
use WebFiori\Ai\Run\PausedRun;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunStats;
use WebFiori\Ai\Run\RunTimeScope;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\InputAwareToolInterface;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Ai\Usage;

/**
 * The time budget in the streaming tool loop (ADR-0067 section 6, #238).
 */
class TimeBudgetStreamingTest extends TestCase {
    private float $now = 0.0;
    private int $tokenCalls = 0;
    private string $servedModel = 'claude-sonnet-4-20250514';
    /** @var array<int, array{0: string, 1: array}> */
    private array $events = [];
    /** @var array<int, array{0: string, 1: string, 2: array}> */
    private array $logs = [];

    public function testSpentBudgetSkipsToolsAndStreamsAFinalAnswerWithoutTools(): void {
        $ran = [];
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'slow'], ['t2', 'other']], 'Checking.'), $this->textTurn('Wrapped up.')]);

        [$tokens, $response] = $this->stream($client, [new Message('user', 'Hi')], $this->options([$this->advancing('slow', 11.0, $ran), $this->recording('other', $ran)], 10.0));

        $this->assertSame(['slow'], $ran);
        $this->assertSame('Wrapped up.', $tokens, 'the tokens of the tool turn are dropped, the final answer streams');
        $this->assertCount(2, $http->getRequests());
        $final = json_decode($http->getRequests()[1]->getBody(), true);
        $this->assertArrayNotHasKey('tools', $final);
        $this->assertStringContainsString('The time limit of 10 seconds was reached, so this tool was not run.', $http->getRequests()[1]->getBody());
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
        $this->assertEquals(new Usage(50, 15), $response->getUsage(), 'both turns, counted once');
        $this->assertCount(1, $this->eventsOf(Status::TIME_LIMIT_REACHED));
        $this->assertCount(1, $this->eventsOf(Status::FINAL_SYNTHESIS));
    }

    public function testASpentBudgetAfterTheLastToolStillStreamsAFinalAnswer(): void {
        $ran = [];
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'slow']]), $this->textTurn('Done.')]);

        [$tokens, $response] = $this->stream($client, [new Message('user', 'Hi')], $this->options([$this->advancing('slow', 11.0, $ran)], 10.0));

        $this->assertSame('Done.', $tokens);
        $this->assertArrayNotHasKey('tools', json_decode($http->getRequests()[1]->getBody(), true));
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
    }

    public function testTheStreamIsUnchangedWhileTimeIsLeft(): void {
        $ran = [];
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'slow']]), $this->textTurn('Done.')]);

        [, $response] = $this->stream($client, [new Message('user', 'Hi')], $this->options([$this->advancing('slow', 5.0, $ran)], 10.0));

        $this->assertArrayHasKey('tools', json_decode($http->getRequests()[1]->getBody(), true));
        $this->assertSame('stop', $response->getFinishReason());
        $this->assertSame([], $this->eventsOf(Status::TIME_LIMIT_REACHED));
    }

    public function testAFailingFinalRequestStreamsTheTextSoFar(): void {
        $ran = [];
        $http = new FakeHttpClient();
        $this->servedModel = 'claude-served-model';
        $http->addStreamingChunks($this->toolUseTurn([['t1', 'slow']], 'I was checking.'));
        $this->servedModel = 'claude-sonnet-4-20250514';
        $http->addStreamingErrorResponse(new HttpResponse(500, [], json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'overloaded']])));
        [$client] = $this->client([], $http);

        [$tokens, $response, $errors] = $this->stream($client, [new Message('user', 'Hi')], $this->options([$this->advancing('slow', 11.0, $ran)], 10.0));

        $this->assertSame('I was checking.', $tokens);
        $this->assertSame([], $errors, 'the failure is not reported to onError');
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
        $this->assertSame('I was checking.', $response->getMessage()->getContent());
        $this->assertSame('claude-served-model', $response->getModel(), 'the model of the turn that answered');
        $this->assertFalse($response->hasToolCalls());
        $this->assertEquals(new Usage(20, 10), $response->getUsage());
        $this->assertSame('The final request after the time limit failed, returning the text so far', $this->warnings()[0][1]);
    }

    public function testNoEmptyChunkIsStreamedWhenThereIsNoTextSoFar(): void {
        $ran = [];
        $http = new FakeHttpClient();
        $http->addStreamingChunks($this->toolUseTurn([['t1', 'slow']]));
        $http->addStreamingErrorResponse(new HttpResponse(500, [], json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'overloaded']])));
        [$client] = $this->client([], $http);

        [, $response] = $this->stream($client, [new Message('user', 'Hi')], $this->options([$this->advancing('slow', 11.0, $ran)], 10.0));

        $this->assertSame(0, $this->tokenCalls);
        $this->assertSame('', $response->getMessage()->getContent());
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
    }

    public function testAResumedStreamThatCannotAskAgainStreamsTheTextBeforeTheQuestion(): void {
        $tool = new class implements InputAwareToolInterface {
            public function execute(array $arguments): string|ToolResponse {
                return ToolResponse::needsInput('Sure?');
            }

            public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
                return 'handled';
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
        $http = new FakeHttpClient();
        $http->addStreamingChunks($this->toolUseTurn([['t1', 'ask']], 'Before asking.'));
        $http->addStreamingErrorResponse(new HttpResponse(500, [], json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'overloaded']])));
        [$client] = $this->client([], $http);
        $options = [ChatOption::TOOLS => [$tool], ChatOption::AUTO_EXECUTE_TOOLS => true];
        [, $paused] = $this->stream($client, [new Message('user', 'Hi')], $options);
        $data = $paused->getPausedRun()->toArray();
        $data['time_used'] = 90.0;

        [$tokens, $response] = $this->stream($client, [], $options + [
            ChatOption::RESUME => PausedRun::fromArray($data),
            ChatOption::RESUME_ANSWER => 'yes',
            ChatOption::RUN_TIME_LIMIT => 60,
            ChatOption::RUN_TIME_SCOPE => RunTimeScope::RUN,
        ]);

        $this->assertSame('Before asking.', $tokens);
        $this->assertSame('Before asking.', $response->getMessage()->getContent());
    }

    public function testAStreamErrorOfTheFinalRequestIsNotReportedEither(): void {
        $ran = [];
        $http = new class extends FakeHttpClient {
            public function sendStreaming(HttpRequest $request, callable $onChunk): void {
                if (count($this->getRequests()) >= 1) {
                    parent::sendStreaming($request, fn () => null);

                    throw new StreamingException('stream broke');
                }
                parent::sendStreaming($request, $onChunk);
            }
        };
        $http->addStreamingChunks($this->toolUseTurn([['t1', 'slow']], 'Partial.'));
        $http->addStreamingChunks($this->textTurn('never'));
        [$client] = $this->client([], $http);

        [$tokens, $response, $errors] = $this->stream($client, [new Message('user', 'Hi')], $this->options([$this->advancing('slow', 11.0, $ran)], 10.0));

        $this->assertSame([], $errors);
        $this->assertSame('Partial.', $tokens);
        $this->assertSame('Partial.', $response->getMessage()->getContent());
        $this->assertSame('stream broke', $this->warnings()[0][2]['error']);
    }

    public function testAFinalRequestThatFailsAfterTokensDoesNotRepeatTheText(): void {
        $ran = [];
        $http = new class extends FakeHttpClient {
            public function sendStreaming(HttpRequest $request, callable $onChunk): void {
                if (count($this->getRequests()) >= 1) {
                    parent::sendStreaming($request, $onChunk);

                    throw new StreamingException('stream broke');
                }
                parent::sendStreaming($request, $onChunk);
            }
        };
        $http->addStreamingChunks($this->toolUseTurn([['t1', 'slow']], 'Partial.'));
        $http->addStreamingChunks($this->textTurn('Half an answ'));
        [$client] = $this->client([], $http);

        [$tokens, $response] = $this->stream($client, [new Message('user', 'Hi')], $this->options([$this->advancing('slow', 11.0, $ran)], 10.0));

        $this->assertSame('Half an answ', $tokens, 'the text so far is not streamed after tokens were');
        $this->assertSame('Partial.', $response->getMessage()->getContent());
    }

    public function testACancelledStreamNeverMakesAFinalRequest(): void {
        $source = new CancellationTokenSource();
        $cancelled = null;
        $http = new FakeHttpClient();
        $http->addStreamingChunks($this->toolUseTurn([['t1', 'cancel']]));
        $http->addStreamingChunks($this->textTurn('never'));
        [$client] = $this->client([], $http);
        $cancelling = new Tool('cancel', 'cancel', ['type' => 'object', 'properties' => new \stdClass()], function () use ($source): string {
            $this->now = 50.0;
            $source->cancel();

            return 'x';
        });
        $options = $this->options([$cancelling], 10.0, $source->getToken()) + [ChatOption::ON_CANCEL => function ($partial) use (&$cancelled): void {
            $cancelled = $partial;
        }];

        [, $response] = $this->stream($client, [new Message('user', 'Hi')], $options);

        $this->assertNull($response, 'onComplete is not called');
        $this->assertNotNull($cancelled);
        $this->assertCount(1, $http->getRequests());
    }

    public function testACancellationDuringTheFinalStreamIsNotSwallowed(): void {
        $ran = [];
        $source = new CancellationTokenSource();
        $cancelled = null;
        $http = new FakeHttpClient();
        $http->addStreamingChunks($this->toolUseTurn([['t1', 'slow']], 'Partial.'));
        $http->addStreamingChunks($this->textTurn('never'));
        [$client] = $this->client([], $http);
        $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status) use ($source): void {
            if ($status === Status::FINAL_SYNTHESIS) {
                $source->cancel();
            }
        }));
        $options = $this->options([$this->advancing('slow', 11.0, $ran)], 10.0, $source->getToken()) + [ChatOption::ON_CANCEL => function ($partial) use (&$cancelled): void {
            $cancelled = $partial;
        }];

        [$tokens, $response] = $this->stream($client, [new Message('user', 'Hi')], $options);

        $this->assertNull($response, 'a cancelled stream is not completed with the text so far');
        $this->assertNotNull($cancelled);
        $this->assertSame('', $tokens);
    }

    public function testANestedStreamWithASpentBudgetCompletesWithoutARequest(): void {
        $ran = [];
        $root = RunContext::root(null, new RunStats(null, null, 10.0, 0.0, fn (): float => $this->now));
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'slow'], ['t2', 'other']], 'Partial finding.'), $this->textTurn('never')]);
        $this->now = 0.0;

        [$tokens, $response] = $this->stream($client, [new Message('user', 'Hi')], [
            ChatOption::TOOLS => [$this->advancing('slow', 11.0, $ran), $this->recording('other', $ran)],
            ChatOption::AUTO_EXECUTE_TOOLS => true,
            ChatOption::RUN_CONTEXT => $root->child('agent'),
        ]);

        $this->assertCount(1, $http->getRequests());
        $this->assertSame('Partial finding.', $tokens);
        $this->assertSame('Partial finding.', $response->getMessage()->getContent());
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
        $this->assertCount(0, $this->eventsOf(Status::FINAL_SYNTHESIS));
    }

    public function testAResumedStreamWithNoTimeLeftRunsTheAnswerThenStreamsAFinalAnswer(): void {
        $tool = new class implements InputAwareToolInterface {
            public function execute(array $arguments): string|ToolResponse {
                return ToolResponse::needsInput('Sure?');
            }

            public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
                return 'handled';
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
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'ask']]), $this->textTurn('Wrapped up.')]);
        $options = [ChatOption::TOOLS => [$tool], ChatOption::AUTO_EXECUTE_TOOLS => true];
        [, $paused] = $this->stream($client, [new Message('user', 'Hi')], $options);
        $data = $paused->getPausedRun()->toArray();
        $data['time_used'] = 90.0;
        $this->events = [];

        [$tokens, $response] = $this->stream($client, [], $options + [
            ChatOption::RESUME => PausedRun::fromArray($data),
            ChatOption::RESUME_ANSWER => 'yes',
            ChatOption::RUN_TIME_LIMIT => 60,
            ChatOption::RUN_TIME_SCOPE => RunTimeScope::RUN,
        ]);

        $this->assertSame('Wrapped up.', $tokens);
        $this->assertArrayNotHasKey('tools', json_decode($http->getRequests()[1]->getBody(), true));
        $this->assertStringContainsString('handled', $http->getRequests()[1]->getBody());
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
        $this->assertSame('run', $this->eventsOf(Status::TIME_LIMIT_REACHED)[0]['scope']);
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function eventsOf(string $status): array {
        return array_values(array_map(fn ($e) => $e[1], array_filter($this->events, fn ($e) => $e[0] === $status)));
    }

    private function warnings(): array {
        return array_values(array_filter($this->logs, fn ($l) => $l[0] === 'warning'));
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

    private function options(array $tools, float $limit, $token = null): array {
        $this->now = 0.0;
        $options = [
            ChatOption::TOOLS => $tools,
            ChatOption::AUTO_EXECUTE_TOOLS => true,
            ChatOption::RUN_CONTEXT => RunContext::root($token, new RunStats(null, null, $limit, 0.0, fn (): float => $this->now)),
        ];

        if ($token !== null) {
            $options[ChatOption::CANCELLATION_TOKEN] = $token;
        }

        return $options;
    }

    /**
     * @return array{0: string, 1: ChatResponse|null, 2: array}
     */
    private function stream(AnthropicClient $client, array $messages, array $options): array {
        $tokens = '';
        $response = null;
        $errors = [];
        $this->tokenCalls = 0;
        $client->streamChat($messages, function (string $t) use (&$tokens): void {
            $this->tokenCalls++;
            $tokens .= $t;
        }, function ($r) use (&$response): void {
            $response = $r;
        }, function ($e) use (&$errors): void {
            $errors[] = $e;
        }, $options);

        return [$tokens, $response, $errors];
    }

    private function client(array $turns, ?FakeHttpClient $http = null): array {
        $http ??= new FakeHttpClient();

        foreach ($turns as $turn) {
            $http->addStreamingChunks($turn);
        }
        $this->events = [];
        $this->logs = [];
        $client = new AnthropicClient(new AnthropicClientConfig(apiKey: 'k', model: 'claude-sonnet-4-20250514'));
        $client->setHttpClient($http);
        $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context): void {
            $this->events[] = [$status, $context];
        }));
        $client->setLogCallback(function (string $level, string $message, array $context): void {
            $this->logs[] = [$level, $message, $context];
        });

        return [$client, $http];
    }

    /**
     * @param array<int, array{0: string, 1: string}> $calls Tool call id and name.
     *
     * @return string[]
     */
    private function toolUseTurn(array $calls, string $precursorText = ''): array {
        $chunks = ['data: '.json_encode(['type' => 'message_start', 'message' => ['id' => 'msg_1', 'model' => $this->servedModel, 'usage' => ['input_tokens' => 20]]])."\n\n"];
        $index = 0;

        if ($precursorText !== '') {
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']])."\n\n";
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $precursorText]])."\n\n";
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_stop', 'index' => 0])."\n\n";
            $index = 1;
        }

        foreach ($calls as [$id, $name]) {
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => $id, 'name' => $name]])."\n\n";
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{}']])."\n\n";
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_stop', 'index' => $index])."\n\n";
            $index++;
        }

        $chunks[] = 'data: '.json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 10]])."\n\n";
        $chunks[] = 'data: '.json_encode(['type' => 'message_stop'])."\n\n";

        return $chunks;
    }

    /**
     * @return string[]
     */
    private function textTurn(string $text): array {
        return [
            'data: '.json_encode(['type' => 'message_start', 'message' => ['id' => 'msg_2', 'model' => 'claude-sonnet-4-20250514', 'usage' => ['input_tokens' => 30]]])."\n\n",
            'data: '.json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']])."\n\n",
            'data: '.json_encode(['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => $text]])."\n\n",
            'data: '.json_encode(['type' => 'content_block_stop', 'index' => 0])."\n\n",
            'data: '.json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 5]])."\n\n",
            'data: '.json_encode(['type' => 'message_stop'])."\n\n",
        ];
    }
}
