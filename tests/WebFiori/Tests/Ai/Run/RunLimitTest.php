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
use WebFiori\Ai\Status;
use WebFiori\Ai\StatusMessageFormatter;
use WebFiori\Ai\Tool\AgentProfile;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\RunAwareToolInterface;
use WebFiori\Ai\Tool\ToolInterface;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * Limits on nesting depth and agent calls for one request (issue #220).
 */
class RunLimitTest extends TestCase {
    public static function badLimits(): array {
        return [
            'negative depth' => [ChatOption::MAX_AGENT_DEPTH, -1],
            'string calls' => [ChatOption::MAX_AGENT_CALLS, '3'],
            'float depth' => [ChatOption::MAX_AGENT_DEPTH, 1.5],
        ];
    }

    public function testAgentCallsAreLimitedAcrossTheWholeRequest(): void {
        $events = [];
        $sub = new CapturingMockProvider('sub', 'ok');
        $agent = new AgentTool('worker', 'Worker', $sub, 'x');
        $parent = $this->client($this->http([
            $this->toolCalls([['c1', 'worker'], ['c2', 'worker']]),
            $this->toolCall('c3', 'worker'),
            $this->text('final'),
        ]), $events);

        $response = $parent->chat([new Message('user', 'go')], $this->options([$agent], [ChatOption::MAX_AGENT_CALLS => 2]));

        $this->assertSame(2, $sub->callCount, 'the third call over two iterations is refused');
        $this->assertCount(2, $response->getNestedRuns());
        $this->assertSame(2, $this->first($events, Status::AGENT_LIMIT_REACHED)['max']);
        $this->assertSame(RunLimit::CALLS, $this->first($events, Status::AGENT_LIMIT_REACHED)['limit']);
        $this->assertSame('c3', $this->first($events, Status::AGENT_LIMIT_REACHED)['tool_call_id']);
    }

    public function testAHandlerChainCannotBypassTheDepthLimit(): void {
        $client = null;
        $handler = new class implements RunAwareToolInterface
        {
            public $client;

            public function execute(array $arguments): string|ToolResponse {
                return 'plain';
            }

            public function executeInRun(array $arguments, RunContext $run): string|ToolResponse {
                return $this->client->chat([new Message('user', 'deeper')], [
                    ChatOption::RUN_CONTEXT => $run->child(),
                    ChatOption::TOOLS => [$this],
                    ChatOption::AUTO_EXECUTE_TOOLS => true,
                ])->getMessage()->getContent();
            }

            public function getDescription(): string {
                return 'Recurses';
            }

            public function getName(): string {
                return 'recurse';
            }

            public function getParameters(): array {
                return ['type' => 'object', 'properties' => new \stdClass()];
            }
        };
        $http = $this->http([
            $this->toolCall('c0', 'recurse'),
            $this->toolCall('c1', 'recurse'),
            $this->toolCall('c2', 'recurse'),
            $this->text('depth 2 answer'),
            $this->text('depth 1 answer'),
            $this->text('final'),
        ]);
        $handler->client = $this->client($http);

        $response = $handler->client->chat([new Message('user', 'go')], $this->options([$handler], [ChatOption::MAX_AGENT_DEPTH => 2]));

        $this->assertSame('final', $response->getMessage()->getContent());
        $this->assertCount(6, $http->getRequests(), 'the call that would start depth 3 is refused, so no request is sent for it');
        $depth2ToolResult = json_decode($http->getRequests()[3]->getBody(), true)['messages'][2]['content'];
        $this->assertStringContainsString('was not run', $depth2ToolResult);
    }

    #[DataProvider('badLimits')]
    public function testALimitThatIsNotANonNegativeIntegerIsRejected(string $option, mixed $value): void {
        $http = new FakeHttpClient();

        try {
            $this->client($http)->chat([new Message('user', 'hi')], [$option => $value]);
            $this->fail('expected InvalidConfigException');
        } catch (InvalidConfigException $e) {
            $this->assertStringContainsString($option, $e->getMessage());
            $this->assertCount(0, $http->getRequests(), 'nothing is sent');
        }
    }

    // ---- AgentTool refuses to run past a limit ------------------------------------

    public function testAnAgentPastTheDepthLimitIsNotRunAndTheModelIsTold(): void {
        $events = [];
        $innerProvider = new CapturingMockProvider('inner', 'inner answer');
        $inner = new AgentTool('inner', 'Inner', $innerProvider, 'Inner.');
        $middleHttp = $this->http([$this->toolCall('m1', 'inner'), $this->text('middle answer')]);
        $middle = new AgentTool('middle', 'Middle', $this->client($middleHttp), new AgentProfile(identity: 'x', tools: [$inner]));
        $parent = $this->client($this->http([$this->toolCall('p1', 'middle'), $this->text('final')]), $events);

        $response = $parent->chat([new Message('user', 'go')], $this->options([$middle], [ChatOption::MAX_AGENT_DEPTH => 1]));

        $this->assertSame('final', $response->getMessage()->getContent());
        $this->assertSame(0, $innerProvider->callCount, 'the agent at depth 2 must not run');
        $toolResult = json_decode($middleHttp->getRequests()[1]->getBody(), true)['messages'][3];
        $this->assertSame('tool', $toolResult['role']);
        $this->assertStringContainsString('Agent "inner" was not run', $toolResult['content']);
        $this->assertStringContainsString('at most 1 level', $toolResult['content']);
        $this->assertSame(['middle'], array_map(fn ($r) => $r->getAgent(), $response->getNestedRuns()));
        $this->assertSame([['name' => 'inner', 'ok' => false]], $response->getNestedRuns()[0]->getToolCalls(), 'the refused call is a failed tool call');

        $limitEvent = $this->first($events, Status::AGENT_LIMIT_REACHED);
        $this->assertSame('inner', $limitEvent['agent']);
        $this->assertSame('m1', $limitEvent['tool_call_id']);
        $this->assertSame(RunLimit::DEPTH, $limitEvent['limit']);
        $this->assertSame(1, $limitEvent['max']);
        $this->assertSame(1, $limitEvent['depth'], 'emitted by the run that tried to call the agent');
    }

    public function testANestedAgentChatDeeperThanTheLimitNamesTheAgent(): void {
        $tooDeep = RunContext::root(null, new RunStats(0))->child('billing');

        try {
            $this->client(new FakeHttpClient())->chat([new Message('user', 'hi')], [ChatOption::RUN_CONTEXT => $tooDeep]);
            $this->fail('expected RunLimitException');
        } catch (RunLimitException $e) {
            $this->assertStringContainsString('Agent "billing" was not run', $e->getMessage());
        }
    }

    // ---- a nested chat() started by a tool handler -------------------------------

    public function testANestedChatDeeperThanTheLimitThrowsBeforeSending(): void {
        $http = new FakeHttpClient();
        $tooDeep = RunContext::root(null, new RunStats(1))->child('a')->child();

        try {
            $this->client($http)->chat([new Message('user', 'hi')], [ChatOption::RUN_CONTEXT => $tooDeep]);
            $this->fail('expected RunLimitException');
        } catch (RunLimitException $e) {
            $this->assertSame(RunLimit::DEPTH, $e->getLimit());
            $this->assertSame(1, $e->getMax());
            $this->assertStringContainsString('The nested run was not run', $e->getMessage());
            $this->assertCount(0, $http->getRequests());
        }
    }

    public function testANestedChatWithinTheLimitRuns(): void {
        $within = RunContext::root(null, new RunStats(1))->child();

        $response = $this->client($this->http([$this->text('ok')]))->chat([new Message('user', 'hi')], [ChatOption::RUN_CONTEXT => $within]);

        $this->assertSame('ok', $response->getMessage()->getContent());
    }

    public function testANestedRunCannotChangeTheLimitsOfItsTree(): void {
        $sub = new CapturingMockProvider('sub', 'ok');
        $agent = new AgentTool('a', 'A', $sub, 'x', options: [ChatOption::MAX_AGENT_DEPTH => 99]);
        $root = RunContext::root(null, new RunStats(1, 3));

        $agent->executeInRun(['task' => 't'], $root->withToolCall('c1'));

        $child = $sub->lastOptions[ChatOption::RUN_CONTEXT];
        $this->assertSame(1, $child->getStats()->getMaxDepth(), 'the child shares the stats of the top-level run');
        $this->assertSame(3, $child->getStats()->getMaxAgentCalls());
    }

    public function testANestedStreamingChatDeeperThanTheLimitThrowsToo(): void {
        $tooDeep = RunContext::root(null, new RunStats(0))->child();

        $this->expectException(RunLimitException::class);

        $this->client(new FakeHttpClient())->streamChat([new Message('user', 'hi')], function (): void
        {
        }, null, null, [ChatOption::RUN_CONTEXT => $tooDeep]);
    }

    public function testDepthLimitAllowsAgentsUpToTheMaximum(): void {
        $innerProvider = new CapturingMockProvider('inner', 'inner answer');
        $inner = new AgentTool('inner', 'Inner', $innerProvider, 'Inner.');
        $middle = new AgentTool('middle', 'Middle', $this->client($this->http([$this->toolCall('m1', 'inner'), $this->text('middle')])), new AgentProfile(identity: 'x', tools: [$inner]));
        $parent = $this->client($this->http([$this->toolCall('p1', 'middle'), $this->text('final')]));

        $parent->chat([new Message('user', 'go')], $this->options([$middle], [ChatOption::MAX_AGENT_DEPTH => 2]));

        $this->assertSame(1, $innerProvider->callCount);
    }

    public function testFormatterHasAMessageForTheLimitStatus(): void {
        $this->assertSame(
            'Skipped billing: the depth limit of 1 was reached.',
            (new StatusMessageFormatter())->format(Status::AGENT_LIMIT_REACHED, ['agent' => 'billing', 'limit' => 'depth', 'max' => 1])
        );
    }

    // ---- the pieces ----------------------------------------------------------------

    public function testLimitMessagesNameTheLimitAndTheMaximum(): void {
        $this->assertSame(
            'Agent "a" was not run: agents may nest at most 2 level(s) deep. Answer with the information you have.',
            (new RunLimit(RunLimit::DEPTH, 2))->message('a')
        );
        $this->assertSame(
            'The nested run was not run: at most 4 agent call(s) are allowed in one request. Answer with the information you have.',
            (new RunLimit(RunLimit::CALLS, 4))->message()
        );
    }

    public function testLimitsAreOffByDefault(): void {
        $probe = $this->probe();

        $this->runChat([$this->toolCall('c1', 'probe'), $this->text('done')], [$probe]);

        $this->assertNull($probe->run->getStats()->getMaxDepth());
        $this->assertNull($probe->run->getStats()->getMaxAgentCalls());
    }

    public function testMaxCallsPerRunIsKeptAndMustNotBeNegative(): void {
        $this->assertNull((new AgentTool('a', 'A', new CapturingMockProvider(), 'x'))->getMaxCallsPerRun());
        $this->assertSame(3, (new AgentTool('a', 'A', new CapturingMockProvider(), 'x', maxCallsPerRun: 3))->getMaxCallsPerRun());

        $this->expectException(\InvalidArgumentException::class);
        new AgentTool('a', 'A', new CapturingMockProvider(), 'x', maxCallsPerRun: -1);
    }

    public function testPerAgentLimitStopsOnlyThatAgent(): void {
        $events = [];
        $limitedProvider = new CapturingMockProvider('limited', 'x');
        $limited = new AgentTool('limited', 'Limited', $limitedProvider, 'x', maxCallsPerRun: 1);
        $freeProvider = new CapturingMockProvider('free', 'y');
        $free = new AgentTool('free', 'Free', $freeProvider, 'y');
        $parent = $this->client($this->http([
            $this->toolCalls([['c1', 'limited'], ['c2', 'limited'], ['c3', 'free'], ['c4', 'free']]),
            $this->text('final'),
        ]), $events);

        $parent->chat([new Message('user', 'go')], $this->options([$limited, $free]));

        $this->assertSame(1, $limitedProvider->callCount);
        $this->assertSame(2, $freeProvider->callCount);
        $event = $this->first($events, Status::AGENT_LIMIT_REACHED);
        $this->assertSame(RunLimit::AGENT_CALLS, $event['limit']);
        $this->assertSame('limited', $event['agent']);
        $this->assertSame('c2', $event['tool_call_id']);
    }

    public function testRefusedAgentsRunNoHooksAndReportNoResult(): void {
        $ran = [];
        $agent = new AgentTool('a', 'A', new CapturingMockProvider(), 'x', maxCallsPerRun: 0);
        $agent->setRunHooks(function () use (&$ran): void
        {
            $ran[] = 'before';
        }, function () use (&$ran): void
        {
            $ran[] = 'after';
        });
        $run = RunContext::root();

        $result = $agent->executeInRun(['task' => 't'], $run);

        $this->assertInstanceOf(ToolResponse::class, $result);
        $this->assertTrue($result->isError());
        $this->assertSame('Agent "a" was not run: it may be called at most 0 time(s) in one request. Answer with the information you have.', $result->getText());
        $this->assertSame([], $ran);
        $this->assertSame([], $run->getStats()->getResults());
        $this->assertSame(0, $run->getStats()->getAgentCalls(), 'a refused call is not counted');
    }

    public function testStreamingAlsoRejectsABadLimitBeforeSending(): void {
        $http = new FakeHttpClient();

        $this->expectException(InvalidConfigException::class);

        try {
            $this->client($http)->streamChat([new Message('user', 'hi')], function (): void
            {
            }, null, null, [ChatOption::MAX_AGENT_CALLS => -2]);
        } finally {
            $this->assertCount(0, $http->getRequests());
        }
    }

    public function testTheAgentCallLimitCountsAgentsAtEveryLevel(): void {
        $innerProvider = new CapturingMockProvider('inner', 'x');
        $inner = new AgentTool('inner', 'Inner', $innerProvider, 'Inner.');
        $middle = new AgentTool('middle', 'Middle', $this->client($this->http([$this->toolCall('m1', 'inner'), $this->text('middle')])), new AgentProfile(identity: 'x', tools: [$inner]));
        $parent = $this->client($this->http([$this->toolCall('p1', 'middle'), $this->text('final')]));

        $parent->chat([new Message('user', 'go')], $this->options([$middle], [ChatOption::MAX_AGENT_CALLS => 1]));

        $this->assertSame(0, $innerProvider->callCount, 'middle used the only call');
    }

    public function testToExceptionCarriesTheLimit(): void {
        $e = (new RunLimit(RunLimit::CALLS, 4))->toException('a');

        $this->assertSame(RunLimit::CALLS, $e->getLimit());
        $this->assertSame(4, $e->getMax());
        $this->assertSame((new RunLimit(RunLimit::CALLS, 4))->message('a'), $e->getMessage());
    }
    // ---- options of the top-level run --------------------------------------------

    public function testTopLevelRunReadsTheLimitOptions(): void {
        $probe = $this->probe();

        $this->runChat([$this->toolCall('c1', 'probe'), $this->text('done')], [$probe], [
            ChatOption::MAX_AGENT_DEPTH => 2,
            ChatOption::MAX_AGENT_CALLS => 5,
        ]);

        $this->assertSame(2, $probe->run->getStats()->getMaxDepth());
        $this->assertSame(5, $probe->run->getStats()->getMaxAgentCalls());
    }

    private function client(FakeHttpClient $http, ?array &$events = null): OpenAIClient {
        $events = [];
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'test-key', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context) use (&$events): void
        {
            $events[] = [$status, $context];
        }));

        return $client;
    }

    // ---- helpers ---------------------------------------------------------------------

    private function first(array $events, string $status): ?array {
        foreach ($events as [$s, $context]) {
            if ($s === $status) {
                return $context;
            }
        }

        return null;
    }

    private function http(array $responses): FakeHttpClient {
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }

        return $http;
    }

    private function options(array $tools, array $extra = []): array {
        return array_merge([ChatOption::TOOLS => $tools, ChatOption::AUTO_EXECUTE_TOOLS => true], $extra);
    }

    private function probe(): ToolInterface {
        return new class implements RunAwareToolInterface
        {
            public ?RunContext $run = null;

            public function execute(array $arguments): string|ToolResponse {
                return 'plain';
            }

            public function executeInRun(array $arguments, RunContext $run): string|ToolResponse {
                $this->run = $run;

                return 'ok';
            }

            public function getDescription(): string {
                return 'Probe';
            }

            public function getName(): string {
                return 'probe';
            }

            public function getParameters(): array {
                return ['type' => 'object', 'properties' => new \stdClass()];
            }
        };
    }

    private function runChat(array $responses, array $tools, array $options = []): void {
        $this->client($this->http($responses))->chat([new Message('user', 'go')], $this->options($tools, $options));
    }

    private function text(string $text): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
        ]));
    }

    private function toolCall(string $id, string $name): HttpResponse {
        return $this->toolCalls([[$id, $name]]);
    }

    private function toolCalls(array $calls): HttpResponse {
        $toolCalls = [];

        foreach ($calls as [$id, $name]) {
            $toolCalls[] = ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{"task":"t"}']];
        }

        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls], 'finish_reason' => 'tool_calls']],
        ]));
    }
}
