<?php

namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\Exception\InvalidConfigException;
use WebFiori\Ai\Exception\RunLimitException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunLimit;
use WebFiori\Ai\Run\RunStats;
use WebFiori\Ai\Run\RunTimeScope;
use WebFiori\Ai\Status;
use WebFiori\Ai\StatusMessageFormatter;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\InputAwareToolInterface;
use WebFiori\Ai\Tool\RunAwareToolInterface;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * The time budget of a run: options, deadline and limit (ADR-0067, #238).
 */
class TimeBudgetTest extends TestCase {
    // ---- RunStats ----------------------------------------------------------------------------

    public function testWithoutABudgetNothingIsLimitedByTime(): void {
        $stats = new RunStats();

        $this->assertNull($stats->getTimeLimit());
        $this->assertNull($stats->getRemainingSeconds());
        $this->assertFalse($stats->isTimeSpent());
        $this->assertNull($stats->findExceededLimit(1, 'agent'));
        $this->assertGreaterThanOrEqual(0.0, $stats->getTimeUsed(), 'the time is counted for the state of a pause, with or without a budget');
        $this->assertLessThan(1.0, $stats->getTimeUsed());
    }

    public function testTheBudgetCountsDownOnTheClock(): void {
        $now = 100.0;
        $stats = new RunStats(null, null, 10.0, 0.0, function () use (&$now): float {
            return $now;
        });

        $this->assertSame(10.0, $stats->getTimeLimit());
        $this->assertSame(10.0, $stats->getRemainingSeconds());
        $this->assertFalse($stats->isTimeSpent());

        $now = 103.5;
        $this->assertSame(3.5, $stats->getTimeUsed());
        $this->assertSame(6.5, $stats->getRemainingSeconds());
        $this->assertFalse($stats->isTimeSpent());

        $now = 109.999;
        $this->assertFalse($stats->isTimeSpent());

        $now = 110.0;
        $this->assertTrue($stats->isTimeSpent(), 'spent at exactly the limit');
        $this->assertSame(0.0, $stats->getRemainingSeconds());

        $now = 150.0;
        $this->assertSame(0.0, $stats->getRemainingSeconds(), 'never below 0');
        $this->assertSame(50.0, $stats->getTimeUsed());
    }

    public function testTimeUsedBeforeIsPartOfTheBudgetInScopeRun(): void {
        $now = 5.0;
        $stats = new RunStats(null, null, 10.0, 4.0, function () use (&$now): float {
            return $now;
        }, RunTimeScope::RUN);

        $this->assertSame(6.0, $stats->getRemainingSeconds());
        $this->assertSame(4.0, $stats->getTimeUsed());

        $now = 11.0;
        $this->assertSame(10.0, $stats->getTimeUsed());
        $this->assertTrue($stats->isTimeSpent());
    }

    public function testTheDefaultClockIsReal(): void {
        $stats = new RunStats(null, null, 3600.0);

        $this->assertGreaterThan(3599.0, $stats->getRemainingSeconds());
        $this->assertLessThanOrEqual(3600.0, $stats->getRemainingSeconds());
        $this->assertGreaterThanOrEqual(0.0, $stats->getTimeUsed());
        $this->assertLessThan(1.0, $stats->getTimeUsed());

        usleep(50000);
        $this->assertGreaterThanOrEqual(0.05, $stats->getTimeUsed(), 'in seconds');
        $this->assertLessThan(0.5, $stats->getTimeUsed(), 'in seconds');
    }

    public function testASpentBudgetRefusesANewRunOfAnyKind(): void {
        $now = 0.0;
        $stats = new RunStats(null, null, 5.0, 0.0, function () use (&$now): float {
            return $now;
        });
        $this->assertNull($stats->findExceededLimit(1, 'agent'));

        $now = 5.0;
        $agent = $stats->findExceededLimit(1, 'agent');
        $plain = $stats->findExceededLimit(1);

        $this->assertSame(RunLimit::TIME, $agent->getLimit());
        $this->assertSame(5.0, $agent->getMax());
        $this->assertSame(RunLimit::TIME, $plain->getLimit(), 'a nested run that is not an agent too');
    }

    public function testTheTimeLimitIsCheckedAfterDepthAndBeforeCalls(): void {
        $stats = new RunStats(1, 0, 1.0, 5.0, fn (): float => 0.0, RunTimeScope::RUN);

        $this->assertSame(RunLimit::DEPTH, $stats->findExceededLimit(2, 'a')->getLimit());
        $this->assertSame(RunLimit::TIME, $stats->findExceededLimit(1, 'a')->getLimit());
    }

    public function testRestoringKeepsTheBudgetOfTheResumingCall(): void {
        $now = 0.0;
        $clock = function () use (&$now): float {
            return $now;
        };

        $stats = RunStats::restore(['agent_calls' => 1], [], 8.0, 3.0, $clock, RunTimeScope::RUN);
        $now = 2.0;

        $this->assertSame(3.0, $stats->getRemainingSeconds());
        $this->assertSame(1, $stats->getAgentCalls());
        $this->assertNull(RunStats::restore([], [])->getTimeLimit());
    }

    public function testTheBudgetIsNotPartOfTheStatsArray(): void {
        $array = (new RunStats(null, null, 5.0))->toArray();

        $this->assertSame(['agent_calls', 'calls_by_agent', 'max_depth', 'max_agent_calls'], array_keys($array));
    }

    // ---- RunLimit and RunContext --------------------------------------------------------------

    public function testTheTimeLimitSaysWhatHappenedToTheModel(): void {
        $limit = new RunLimit(RunLimit::TIME, 0.5);

        $this->assertSame('time', RunLimit::TIME);
        $this->assertSame(0.5, $limit->getMax());
        $this->assertSame('Agent "billing" was not run: the time limit of 0.5 second(s) was reached. Answer with the information you have.', $limit->message('billing'));
        $this->assertSame('The nested run was not run: the time limit of 60 second(s) was reached. Answer with the information you have.', (new RunLimit(RunLimit::TIME, 60))->message());
    }

    public function testTheTimeLimitBecomesAnException(): void {
        $e = (new RunLimit(RunLimit::TIME, 1.5))->toException('billing');

        $this->assertInstanceOf(RunLimitException::class, $e);
        $this->assertSame('time', $e->getLimit());
        $this->assertSame(1.5, $e->getMax());
        $this->assertStringContainsString('time limit of 1.5', $e->getMessage());
    }

    public function testIntegerLimitsKeepTheirType(): void {
        $this->assertSame(2, (new RunLimit(RunLimit::DEPTH, 2))->getMax());
        $this->assertSame(2, (new RunLimit(RunLimit::DEPTH, 2))->toException()->getMax());
    }

    public function testTheStatusMessageNamesTheTimeLimit(): void {
        $this->assertSame(
            'Skipped billing: the time limit of 30 was reached.',
            (new StatusMessageFormatter())->format(Status::AGENT_LIMIT_REACHED, ['agent' => 'billing', 'limit' => 'time', 'max' => 30])
        );
    }

    public function testARunContextReportsTheTimeLeft(): void {
        $this->assertNull(RunContext::root()->getRemainingSeconds());

        $run = RunContext::root(null, new RunStats(null, null, 3600.0));
        $this->assertGreaterThan(3599.0, $run->getRemainingSeconds());
        $this->assertSame($run->getStats()->getRemainingSeconds() > 3599.0, $run->child('a')->getRemainingSeconds() > 3599.0, 'shared by nested runs');
        $this->assertSame(RunTimeScope::CALL, RunTimeScope::from('call'));
        $this->assertSame(RunTimeScope::RUN, RunTimeScope::from('run'));
        $this->assertSame('run_time_limit', ChatOption::RUN_TIME_LIMIT);
        $this->assertSame('run_time_scope', ChatOption::RUN_TIME_SCOPE);
    }

    // ---- the options of chat() ----------------------------------------------------------------

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidLimits(): array {
        return [
            'zero' => [0],
            'negative' => [-1],
            'negative float' => [-0.5],
            'a string' => ['60'],
            'a boolean' => [true],
            'an array' => [[60]],
            'infinite' => [INF],
            'not a number' => [NAN],
        ];
    }

    #[DataProvider('invalidLimits')]
    public function testAnInvalidLimitIsRejectedBeforeAnyRequest(mixed $limit): void {
        [$client, $http] = $this->client([]);

        foreach ([
            fn () => $client->chat([new Message('user', 'Hi')], [ChatOption::RUN_TIME_LIMIT => $limit]),
            fn () => $client->streamChat([new Message('user', 'Hi')], fn () => null, null, null, [ChatOption::RUN_TIME_LIMIT => $limit]),
        ] as $call) {
            try {
                $call();
                $this->fail('expected InvalidConfigException');
            } catch (InvalidConfigException $e) {
                $this->assertSame('run_time_limit', $e->getOptionName());
            }
        }
        $this->assertCount(0, $http->getRequests());
    }

    public function testTheToolsOfARunSeeTheTimeLeft(): void {
        foreach ([60, 0.5] as $limit) {
            $seen = [];
            [$client] = $this->client([$this->toolCall('c1', 'probe'), $this->text('ok')]);

            $client->chat([new Message('user', 'Hi')], $this->options([$this->probe($seen)], [ChatOption::RUN_TIME_LIMIT => $limit]));

            $this->assertCount(1, $seen);
            $this->assertGreaterThan(0.0, $seen[0]);
            $this->assertLessThanOrEqual((float) $limit, $seen[0]);
            $this->assertGreaterThan($limit - 0.5, $seen[0]);
        }
    }

    public function testWithoutALimitTheToolsSeeNoBudget(): void {
        $seen = [];
        [$client] = $this->client([$this->toolCall('c1', 'probe'), $this->text('ok')]);

        $client->chat([new Message('user', 'Hi')], $this->options([$this->probe($seen)]));

        $this->assertSame([null], $seen);
    }

    public function testAScopeNeedsALimit(): void {
        [$client, $http] = $this->client([]);

        try {
            $client->chat([new Message('user', 'Hi')], [ChatOption::RUN_TIME_SCOPE => RunTimeScope::RUN]);
            $this->fail('expected InvalidConfigException');
        } catch (InvalidConfigException $e) {
            $this->assertSame('run_time_scope', $e->getOptionName());
            $this->assertStringContainsString('RUN_TIME_LIMIT', $e->getMessage());
            $this->assertCount(0, $http->getRequests());
        }
    }

    public function testAScopeMustBeARunTimeScope(): void {
        foreach (['run', 5, true] as $scope) {
            [$client, $http] = $this->client([]);

            try {
                $client->chat([new Message('user', 'Hi')], [ChatOption::RUN_TIME_LIMIT => 10, ChatOption::RUN_TIME_SCOPE => $scope]);
                $this->fail('expected InvalidConfigException');
            } catch (InvalidConfigException $e) {
                $this->assertSame('run_time_scope', $e->getOptionName());
                $this->assertCount(0, $http->getRequests());
            }
        }
    }

    public function testBothScopesAreAccepted(): void {
        foreach ([RunTimeScope::CALL, RunTimeScope::RUN] as $scope) {
            [$client] = $this->client([$this->text('ok')]);

            $response = $client->chat([new Message('user', 'Hi')], [ChatOption::RUN_TIME_LIMIT => 10, ChatOption::RUN_TIME_SCOPE => $scope]);

            $this->assertSame('ok', $response->getMessage()->getContent());
        }
    }

    public function testANestedCallCannotChangeTheBudgetOfItsTree(): void {
        $seen = [];
        [$client] = $this->client([$this->toolCall('c1', 'probe'), $this->text('ok')]);
        $root = RunContext::root(null, new RunStats(null, null, 3600.0));

        $client->chat([new Message('user', 'Hi')], $this->options([$this->probe($seen)], [ChatOption::RUN_CONTEXT => $root->child('a'), ChatOption::RUN_TIME_LIMIT => 5]));

        $this->assertGreaterThan(3000.0, $seen[0], 'the limit of the tree, not the 5 seconds of the call');
    }

    public function testANestedChatPastTheDeadlineThrowsBeforeSending(): void {
        $now = 0.0;
        $root = RunContext::root(null, new RunStats(null, null, 5.0, 0.0, function () use (&$now): float {
            return $now;
        }));
        [$client, $http] = $this->client([$this->text('never')]);
        $now = 6.0;

        foreach ([
            fn () => $client->chat([new Message('user', 'Hi')], [ChatOption::RUN_CONTEXT => $root->child()]),
            fn () => $client->streamChat([new Message('user', 'Hi')], fn () => null, null, null, [ChatOption::RUN_CONTEXT => $root->child()]),
        ] as $call) {
            try {
                $call();
                $this->fail('expected RunLimitException');
            } catch (RunLimitException $e) {
                $this->assertSame(RunLimit::TIME, $e->getLimit());
                $this->assertSame(5.0, $e->getMax());
            }
        }
        $this->assertCount(0, $http->getRequests());
    }

    public function testAnAgentIsNotStartedPastTheDeadline(): void {
        $events = [];
        $now = 0.0;
        $root = RunContext::root(null, new RunStats(null, null, 5.0, 0.0, function () use (&$now): float {
            return $now;
        }), new CallbackStatusEmitter(function (string $status, array $context) use (&$events): void {
            $events[] = [$status, $context];
        }));
        $provider = new CapturingMockProvider('sub', 'agent says hi');
        $agent = new AgentTool('billing', 'Billing', $provider, 'x');

        $this->assertSame('agent says hi', $agent->executeInRun(['task' => 't'], $root->withToolCall('c1')));
        $this->assertSame(1, $provider->callCount, 'within the budget it runs');

        $now = 5.0;
        $result = $agent->executeInRun(['task' => 't'], $root->withToolCall('c2'));

        $this->assertSame(1, $provider->callCount);
        $this->assertTrue($result->isError());
        $this->assertStringContainsString('the time limit of 5 second(s) was reached', $result->getText());
        $limit = array_values(array_filter($events, fn ($e) => $e[0] === Status::AGENT_LIMIT_REACHED));
        $this->assertSame('time', $limit[0][1]['limit']);
        $this->assertSame(5.0, $limit[0][1]['max']);
        $this->assertSame('c2', $limit[0][1]['tool_call_id']);
    }

    public function testAResumingCallStartsItsOwnBudget(): void {
        $seen = [];
        $tool = new class ($seen) implements InputAwareToolInterface {
            public function __construct(private array &$seen) {
            }

            public function execute(array $arguments): string|ToolResponse {
                return ToolResponse::needsInput('Sure?');
            }

            public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
                $this->seen[] = $run->getRemainingSeconds();

                return 'done';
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
        [$client] = $this->client([$this->toolCall('c1', 'ask'), $this->text('ok')]);
        $options = $this->options([$tool]);
        $paused = $client->chat([new Message('user', 'Hi')], $options + [ChatOption::RUN_TIME_LIMIT => 1])->getPausedRun();

        $client->resume($paused, 'yes', $options + [ChatOption::RUN_TIME_LIMIT => 60]);

        $this->assertGreaterThan(59.0, $seen[0]);
        $this->assertLessThanOrEqual(60.0, $seen[0]);
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function probe(array &$seen): RunAwareToolInterface {
        return new class ($seen) implements RunAwareToolInterface {
            public function __construct(private array &$seen) {
            }

            public function execute(array $arguments): string|ToolResponse {
                return 'x';
            }

            public function executeInRun(array $arguments, RunContext $run): string|ToolResponse {
                $this->seen[] = $run->getRemainingSeconds();

                return 'probed';
            }

            public function getDescription(): string {
                return 'probe';
            }

            public function getName(): string {
                return 'probe';
            }

            public function getParameters(): array {
                return ['type' => 'object', 'properties' => new \stdClass()];
            }
        };
    }

    /**
     * @return array{0: OpenAIClient, 1: FakeHttpClient}
     */
    private function client(array $responses): array {
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);

        return [$client, $http];
    }

    private function options(array $tools, array $extra = []): array {
        return $extra + [ChatOption::TOOLS => $tools, ChatOption::AUTO_EXECUTE_TOOLS => true];
    }

    private function text(string $text): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
        ]));
    }

    private function toolCall(string $id, string $name): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{}']],
            ]], 'finish_reason' => 'tool_calls']],
        ]));
    }
}
