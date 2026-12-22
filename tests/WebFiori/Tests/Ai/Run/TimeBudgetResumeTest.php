<?php

namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Exception\ResumeStateException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\PausedRun;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunStats;
use WebFiori\Ai\Run\RunTimeScope;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\InputAwareToolInterface;
use WebFiori\Ai\Tool\ToolResponse;

/**
 * The time budget across a pause: the state and the two scopes (ADR-0067 section 2, #238).
 */
class TimeBudgetResumeTest extends TestCase {
    private const KEY = 'k1-0123456789abcdef0123456789abcdef';

    private float $now = 0.0;
    /** @var array<int, array{0: string, 1: array}> */
    private array $events = [];
    /** @var array<int, float|null> */
    private array $seen = [];

    // ---- the state ---------------------------------------------------------------------------

    public function testAPausedRunRecordsTheTimeItWorked(): void {
        [$client] = $this->client([$this->toolCalls('c1')]);

        $paused = $client->chat([new Message('user', 'Hi')], $this->fakeClockOptions(10.0, 3.0))->getPausedRun();

        $this->assertSame(3.0, $paused->getTimeUsed());
        $this->assertSame(3.0, $paused->toArray()['time_used']);
        $this->assertSame(3.0, PausedRun::fromArray(json_decode(json_encode($paused->toArray()), true))->getTimeUsed());
    }

    public function testTheTimeIsRecordedWithoutABudgetToo(): void {
        [$client] = $this->client([$this->toolCalls('c1')]);

        $paused = $client->chat([new Message('user', 'Hi')], $this->options())->getPausedRun();

        $this->assertGreaterThanOrEqual(0.0, $paused->getTimeUsed());
        $this->assertLessThan(1.0, $paused->getTimeUsed());
    }

    public function testTheTimeIsPartOfTheSignedData(): void {
        $data = $this->state(12.5)->toArray(self::KEY);
        $this->assertSame(12.5, $data['time_used']);

        $data['time_used'] = 0.0;

        try {
            PausedRun::fromArray($data, self::KEY);
            $this->fail('expected ResumeStateException');
        } catch (ResumeStateException $e) {
            $this->assertSame(ResumeStateException::REASON_BAD_SIGNATURE, $e->getReason());
        }
    }

    public function testAStateWithoutTheFieldCountsAsZero(): void {
        $data = $this->state(5.0)->toArray();
        unset($data['time_used']);

        $this->assertSame(0.0, PausedRun::fromArray($data)->getTimeUsed());
        $this->assertSame(0.0, $this->state(0.0)->getTimeUsed());
    }

    public function testAnIntegerIsAccepted(): void {
        $data = $this->state(5.0)->toArray();
        $data['time_used'] = 7;

        $this->assertSame(7.0, PausedRun::fromArray($data)->getTimeUsed());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidTimes(): array {
        return ['a string' => ['7'], 'negative' => [-1.0], 'a boolean' => [true], 'an array' => [[1]], 'infinite' => [INF]];
    }

    #[DataProvider('invalidTimes')]
    public function testAnInvalidTimeIsAFormatError(mixed $value): void {
        $data = $this->state(5.0)->toArray();
        $data['time_used'] = $value;

        try {
            PausedRun::fromArray($data);
            $this->fail('expected ResumeStateException');
        } catch (ResumeStateException $e) {
            $this->assertSame(ResumeStateException::REASON_INVALID_FORMAT, $e->getReason());
            $this->assertStringContainsString('time_used', $e->getMessage());
        }
    }

    public function testTheTimeAddsUpAcrossPausesWhateverTheScope(): void {
        [$client] = $this->client([$this->toolCalls('c1'), $this->toolCalls('c2')]);
        $first = $client->chat([new Message('user', 'Hi')], $this->fakeClockOptions(10.0, 3.0))->getPausedRun();
        $data = $first->toArray();
        $data['time_used'] = 40.0;

        $second = $client->resume(PausedRun::fromArray($data), 'yes', $this->options() + [ChatOption::RUN_TIME_LIMIT => 600]);

        $this->assertTrue($second->isPaused());
        $this->assertGreaterThanOrEqual(40.0, $second->getPausedRun()->getTimeUsed(), 'scope CALL does not count it, but it is kept');
        $this->assertLessThan(41.0, $second->getPausedRun()->getTimeUsed());
    }

    // ---- the scopes --------------------------------------------------------------------------

    public function testScopeCallStartsANewBudgetOnResume(): void {
        [$client] = $this->client([$this->toolCalls('c1'), $this->text('ok')]);
        $paused = $client->chat([new Message('user', 'Hi')], $this->options())->getPausedRun();
        $data = $paused->toArray();
        $data['time_used'] = 100.0;

        $client->resume(PausedRun::fromArray($data), 'yes', $this->options() + [ChatOption::RUN_TIME_LIMIT => 60]);

        $this->assertGreaterThan(59.0, $this->seen[0]);
        $this->assertLessThanOrEqual(60.0, $this->seen[0]);
    }

    public function testScopeRunContinuesWithWhatIsLeft(): void {
        [$client] = $this->client([$this->toolCalls('c1'), $this->text('ok')]);
        $paused = $client->chat([new Message('user', 'Hi')], $this->options())->getPausedRun();
        $data = $paused->toArray();
        $data['time_used'] = 50.0;

        $client->resume(PausedRun::fromArray($data), 'yes', $this->options() + [ChatOption::RUN_TIME_LIMIT => 60, ChatOption::RUN_TIME_SCOPE => RunTimeScope::RUN]);

        $this->assertGreaterThan(9.0, $this->seen[0]);
        $this->assertLessThanOrEqual(10.0, $this->seen[0]);
    }

    public function testScopeRunWithTheBudgetAlreadySpentRunsTheAnswerThenAsksOnceWithoutTools(): void {
        [$client, $http] = $this->client([$this->toolCalls('c1'), $this->text('Wrapped up.')]);
        $paused = $client->chat([new Message('user', 'Hi')], $this->options())->getPausedRun();
        $data = $paused->toArray();
        $data['time_used'] = 70.0;

        $response = $client->resume(PausedRun::fromArray($data), 'yes', $this->options() + [ChatOption::RUN_TIME_LIMIT => 60, ChatOption::RUN_TIME_SCOPE => RunTimeScope::RUN]);

        $this->assertSame([0.0], $this->seen, 'the answered call ran, with no time left');
        $this->assertCount(2, $http->getRequests());
        $final = json_decode($http->getRequests()[1]->getBody(), true);
        $this->assertArrayNotHasKey('tools', $final);
        $this->assertSame('handled c1', $final['messages'][2]['content']);
        $this->assertSame('Wrapped up.', $response->getMessage()->getContent());
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
        $reached = array_values(array_filter($this->events, fn ($e) => $e[0] === Status::TIME_LIMIT_REACHED));
        $this->assertCount(1, $reached);
        $this->assertSame('run', $reached[0][1]['scope']);
        $this->assertSame(60.0, $reached[0][1]['limit_seconds']);
        $this->assertGreaterThanOrEqual(70.0, $reached[0][1]['used_seconds']);
    }

    public function testScopeCallNeverStartsSpent(): void {
        [$client, $http] = $this->client([$this->toolCalls('c1'), $this->text('ok')]);
        $paused = $client->chat([new Message('user', 'Hi')], $this->options())->getPausedRun();
        $data = $paused->toArray();
        $data['time_used'] = 1000.0;

        $response = $client->resume(PausedRun::fromArray($data), 'yes', $this->options() + [ChatOption::RUN_TIME_LIMIT => 60]);

        $this->assertSame('stop', $response->getFinishReason());
        $this->assertSame([], array_filter($this->events, fn ($e) => $e[0] === Status::TIME_LIMIT_REACHED));
    }

    // ---- RunStats ----------------------------------------------------------------------------

    public function testTheCarriedTimeCountsOnlyInScopeRun(): void {
        $now = 5.0;
        $clock = function () use (&$now): float {
            return $now;
        };
        $call = new RunStats(null, null, 10.0, 4.0, $clock, RunTimeScope::CALL);
        $run = new RunStats(null, null, 10.0, 4.0, $clock, RunTimeScope::RUN);
        $now = 8.0;

        $this->assertSame(7.0, $call->getTimeUsed(), 'carried plus elapsed, for the state of a pause');
        $this->assertSame(7.0, $call->getRemainingSeconds(), 'only the 3 elapsed seconds count');
        $this->assertSame(7.0, $run->getTimeUsed());
        $this->assertSame(3.0, $run->getRemainingSeconds());

        $now = 14.0;
        $this->assertFalse($call->isTimeSpent(), '9 seconds elapsed of 10');
        $this->assertTrue($run->isTimeSpent());
        $this->assertSame(RunTimeScope::RUN, $run->getTimeScope());
        $this->assertSame(RunTimeScope::CALL, (new RunStats())->getTimeScope());
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function state(float $timeUsed): PausedRun {
        return new PausedRun(
            'run_1',
            1700000000,
            'openai',
            'gpt-4o',
            [new Message('user', 'Hi')],
            [],
            [new \WebFiori\Ai\Run\PendingInput('c1', 'ask', [], 'Sure?', [])],
            1,
            null,
            [],
            ['agent_calls' => 0, 'calls_by_agent' => [], 'max_depth' => null, 'max_agent_calls' => null],
            $timeUsed
        );
    }

    /**
     * The tool: asks on execute(), and on an answer notes the time left.
     */
    private function tool(): InputAwareToolInterface {
        return new class ($this->seen, $this) implements InputAwareToolInterface {
            public function __construct(private array &$seen, private TimeBudgetResumeTest $test) {
            }

            public function execute(array $arguments): string|ToolResponse {
                $this->test->moveClock();

                return ToolResponse::needsInput('Sure?');
            }

            public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
                $this->seen[] = $run->getRemainingSeconds();

                return 'handled '.$run->getToolCallId();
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
    }

    public function moveClock(): void {
        $this->now += $this->step;
    }

    private float $step = 0.0;

    private function options(): array {
        return [ChatOption::TOOLS => [$this->tool()], ChatOption::AUTO_EXECUTE_TOOLS => true];
    }

    /**
     * Options of a first call whose clock the tool moves by $step seconds.
     */
    private function fakeClockOptions(float $limit, float $step): array {
        $this->now = 0.0;
        $this->step = $step;

        return $this->options() + [
            ChatOption::RUN_CONTEXT => RunContext::root(null, new RunStats(null, null, $limit, 0.0, fn (): float => $this->now)),
        ];
    }

    private function client(array $responses): array {
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }
        $this->events = [];
        $this->seen = [];
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context): void {
            $this->events[] = [$status, $context];
        }));

        return [$client, $http];
    }

    private function text(string $text): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
        ]));
    }

    private function toolCalls(string $id): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => $id, 'type' => 'function', 'function' => ['name' => 'ask', 'arguments' => '{}']],
            ]], 'finish_reason' => 'tool_calls']],
        ]));
    }
}
