<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Status;
use WebFiori\Ai\StatusMessageFormatter;
use WebFiori\Ai\Tool\AgentProfile;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\DomainBoundaries;
use WebFiori\Ai\Tool\RunAwareToolInterface;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolInterface;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * Status events carry the run they belong to, and nested runs reach the emitter
 * of the whole request (ADR-0064, issue #218).
 */
class RunEventsTest extends TestCase {
    public function testAFailedAgentEmitsAgentFailedAndNotAgentCompleted(): void {
        $events = [];
        $discard = [];
        $subHttp = new FakeHttpClient();
        $subHttp->addResponse(new HttpResponse(500, [], json_encode(['error' => ['message' => 'upstream is down']])));
        $sub = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $sub->setHttpClient($subHttp);
        $agent = new AgentTool('billing', 'Billing', $sub, 'You handle billing.');
        $parent = $this->client($this->http([$this->toolCall('call_1', 'billing'), $this->text('final')]), $events);

        $parent->chat([new Message('user', 'go')], $this->options([$agent]));

        $failed = $this->first($events, Status::AGENT_FAILED);
        $this->assertSame('billing', $failed['agent']);
        $this->assertSame('call_1', $failed['tool_call_id']);
        $this->assertFalse($failed['ok']);
        $this->assertStringContainsString('upstream is down', $failed['error']);
        $this->assertIsInt($failed['duration_ms']);
        $this->assertNull($this->first($events, Status::AGENT_COMPLETED));
        $this->assertNotNull($this->first($events, Status::AGENT_STARTED));
    }

    public function testAgentEventsKeepTheCalledAgentsNameWhenEmittedFromANestedRun(): void {
        $events = [];
        $discard = [];
        $inner = new AgentTool('inner', 'Inner', $this->client($this->http([$this->text('inner answer')]), $discard), 'You are inner.');
        $middleClient = $this->client($this->http([$this->toolCall('call_m', 'inner'), $this->text('middle answer')]), $discard);
        $middle = new AgentTool('middle', 'Middle', $middleClient, new AgentProfile(identity: 'You are middle.', tools: [$inner]));
        $parent = $this->client($this->http([$this->toolCall('call_p', 'middle'), $this->text('final')]), $events);

        $parent->chat([new Message('user', 'go')], $this->options([$middle]));

        $started = array_values(array_filter($events, fn (array $e) => $e[0] === Status::AGENT_STARTED));
        $this->assertSame(['middle', 'inner'], array_map(fn (array $e) => $e[1]['agent'], $started));
        $this->assertSame(1, $started[1][1]['depth'], 'the inner agent was called from the depth 1 run');
    }

    // ---- agent lifecycle events -----------------------------------------------------

    public function testAgentLifecycleEventsAreEmittedByTheCallingRun(): void {
        $events = [];
        $discard = [];
        $agent = new AgentTool('billing', 'Billing', $this->client($this->http([$this->text('billing answer')]), $discard), 'You handle billing.');
        $parent = $this->client($this->http([$this->toolCall('call_1', 'billing'), $this->text('final')]), $events);

        $parent->chat([new Message('user', 'go')], $this->options([$agent]));

        $started = $this->first($events, Status::AGENT_STARTED);
        $completed = $this->first($events, Status::AGENT_COMPLETED);
        $this->assertSame('billing', $started['agent']);
        $this->assertSame('call_1', $started['tool_call_id']);
        $this->assertArrayNotHasKey('depth', $started, 'emitted by the top-level run');
        $this->assertSame('billing', $completed['agent']);
        $this->assertSame('call_1', $completed['tool_call_id']);
        $this->assertTrue($completed['ok']);
        $this->assertIsInt($completed['duration_ms']);
        $this->assertNull($this->first($events, Status::AGENT_FAILED));
    }

    public function testAgentRunOutsideTheLoopWithoutAnEmitterEmitsNothing(): void {
        $agent = new AgentTool('billing', 'Billing', new CapturingMockProvider('sub', 'ok'), 'You handle billing.');

        $this->assertSame('ok', $agent->execute(['task' => 'hi']));
    }

    public function testAHandlerThatPassesAChildContextIsTaggedAndOneThatDoesNotIsNot(): void {
        $events = [];
        $client = $this->client($this->http([
            $this->toolCall('call_1', 'with_context'),
            $this->text('nested one'),
            $this->toolCall('call_2', 'without_context'),
            $this->text('nested two'),
            $this->text('final'),
        ]), $events);
        $with = $this->nestedChatTool($client, 'with_context', true);
        $without = $this->nestedChatTool($client, 'without_context', false);

        $client->chat([new Message('user', 'go')], $this->options([$with, $without]));

        $tagged = $this->withDepth($events, 1);
        $this->assertNotEmpty($tagged);
        $this->assertArrayNotHasKey('agent', $tagged[0][1], 'a nested chat that is not an agent has no agent key');
        $this->assertSame('call_1', $tagged[0][1]['parent_tool_call_id']);
        $roots = array_filter($events, fn (array $e) => $e[0] === Status::PREPARING && !isset($e[1]['depth']));
        $this->assertCount(2, $roots, 'the request itself and the call without a context');
        $this->assertCount(2, array_unique(array_column(array_column($roots, 1), 'run_id')), 'the call without a context is a separate top-level run');
    }

    public function testAnAgentOnTheSameClientEmitsEachEventOnceAndTagged(): void {
        $events = [];
        $client = $this->client($this->http([
            $this->toolCall('call_1', 'self_agent'),
            $this->text('agent answer'),
            $this->text('final'),
        ]), $events);
        $agent = new AgentTool('self_agent', 'Uses the same client', $client, 'You are the agent.');

        $client->chat([new Message('user', 'go')], $this->options([$agent]));

        $nested = $this->withDepth($events, 1);
        $statuses = array_column($nested, 0);
        $this->assertSame(array_unique($statuses), $statuses, 'no event of the nested run is emitted twice');
        $this->assertContains(Status::COMPLETED, $statuses);
    }

    public function testAnAgentThatTheBoundaryBlocksEmitsNoAgentEvents(): void {
        $events = [];
        $profile = new AgentProfile(
            identity: 'You are Business AI.',
            domainBoundaries: new DomainBoundaries(blockPatterns: ['weather'], redirectTemplate: 'Outside my focus.'),
        );
        $agent = new AgentTool('business', 'Business', new CapturingMockProvider(), $profile);
        $parent = $this->client($this->http([$this->toolCall('call_1', 'business', '{"task":"the weather"}'), $this->text('final')]), $events);

        $parent->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertNull($this->first($events, Status::AGENT_STARTED));
        $this->assertNull($this->first($events, Status::AGENT_COMPLETED));
    }

    public function testATopLevelRunWithItsOwnSinkSendsItsEventsOnlyThere(): void {
        $clientEvents = [];
        $sinkEvents = [];
        $client = $this->client($this->http([$this->text('hi')]), $clientEvents);
        $sink = new CallbackStatusEmitter(function (string $status, array $context) use (&$sinkEvents): void
        {
            $sinkEvents[] = [$status, $context];
        });
        $run = RunContext::root(null, null, $sink);

        $client->chat([new Message('user', 'hi')], [ChatOption::RUN_CONTEXT => $run]);

        $this->assertSame([], $clientEvents, 'the run chose its emitter, so the client emitter is not used');
        $this->assertContains(Status::COMPLETED, array_column($sinkEvents, 0));
        $this->assertSame($run->getRunId(), $sinkEvents[0][1]['run_id']);
    }

    public function testContextEmitTagsTheEventAndSendsItToTheSink(): void {
        $events = [];
        $sink = new CallbackStatusEmitter(function (string $status, array $context) use (&$events): void
        {
            $events[] = [$status, $context];
        });
        $child = RunContext::root(null, null, $sink)->withToolCall('call_1')->child('billing');

        $child->emit('custom', ['x' => 1]);

        $this->assertSame([['custom', [
            'x' => 1,
            'run_id' => $child->getRunId(),
            'depth' => 1,
            'parent_tool_call_id' => 'call_1',
            'agent' => 'billing',
        ]]], $events);
    }

    public function testContextWithoutASinkIgnoresEmit(): void {
        RunContext::root()->emit('custom');

        $this->assertNull(RunContext::root()->getEventSink());
    }

    public function testEventDataThatTheClientAlreadyEmitsIsKept(): void {
        $events = [];
        $client = $this->client($this->http([$this->text('hi')]), $events);

        $client->chat([new Message('user', 'hi')]);

        $preparing = $this->first($events, Status::PREPARING);
        $this->assertSame('gpt-4o', $preparing['model']);
        $this->assertSame(1, $preparing['message_count']);
    }

    // ---- nested runs reach the emitter of the whole request --------------------------

    public function testEventsOfAnAgentWithItsOwnClientReachTheParentEmitterTagged(): void {
        $parentEvents = [];
        $subEvents = [];
        $sub = $this->client($this->http([$this->text('billing answer')]), $subEvents);
        $agent = new AgentTool('billing', 'Billing', $sub, 'You handle billing.');
        $parent = $this->client($this->http([$this->toolCall('call_1', 'billing'), $this->text('final')]), $parentEvents);

        $parent->chat([new Message('user', 'go')], $this->options([$agent]));

        $nested = $this->withDepth($parentEvents, 1);
        $this->assertNotEmpty($nested, 'the parent emitter must see the nested run');

        foreach ($nested as [$status, $context]) {
            $this->assertSame('billing', $context['agent'], $status);
            $this->assertSame('call_1', $context['parent_tool_call_id'], $status);
        }
        $this->assertContains(Status::SENDING_REQUEST, array_column($nested, 0));
        $this->assertContains(Status::COMPLETED, array_column($nested, 0));
    }
    // ---- top-level events -------------------------------------------------------

    public function testEventsOfATopLevelRunCarryOnlyTheRunId(): void {
        $events = [];
        $client = $this->client($this->http([$this->text('hi')]), $events);

        $client->chat([new Message('user', 'hi')]);

        $this->assertNotEmpty($events);
        $runIds = array_unique(array_column(array_column($events, 1), 'run_id'));
        $this->assertCount(1, $runIds, 'every event of one run has the same run id');

        foreach ($events as [$status, $context]) {
            $this->assertArrayNotHasKey('depth', $context, $status);
            $this->assertArrayNotHasKey('agent', $context, $status);
            $this->assertArrayNotHasKey('parent_tool_call_id', $context, $status);
        }
    }

    public function testFormatterHasMessagesForTheAgentStatuses(): void {
        $formatter = new StatusMessageFormatter();

        $this->assertSame('Asking billing...', $formatter->format(Status::AGENT_STARTED, ['agent' => 'billing']));
        $this->assertSame('billing finished in 40ms.', $formatter->format(Status::AGENT_COMPLETED, ['agent' => 'billing', 'duration_ms' => 40]));
        $this->assertSame('billing failed after 40ms: boom', $formatter->format(Status::AGENT_FAILED, ['agent' => 'billing', 'duration_ms' => 40, 'error' => 'boom']));
    }

    public function testNestingTwoLevelsDeepTagsTheDepthAndTheCallingTool(): void {
        $events = [];
        $discard = [];
        $inner = new AgentTool('inner', 'Inner', $this->client($this->http([$this->text('inner answer')]), $discard), 'You are inner.');
        $middleClient = $this->client($this->http([$this->toolCall('call_m', 'inner'), $this->text('middle answer')]), $discard);
        $middle = new AgentTool('middle', 'Middle', $middleClient, new AgentProfile(identity: 'You are middle.', tools: [$inner]));
        $parent = $this->client($this->http([$this->toolCall('call_p', 'middle'), $this->text('final')]), $events);

        $parent->chat([new Message('user', 'go')], $this->options([$middle]));

        $deep = $this->withDepth($events, 2);
        $this->assertNotEmpty($deep);

        foreach ($deep as [$status, $context]) {
            if (str_starts_with($status, 'agent_')) {
                continue;
            }
            $this->assertSame('inner', $context['agent'], $status);
            $this->assertSame('call_m', $context['parent_tool_call_id'], $status);
        }
    }

    public function testNonStreamingFinalSynthesisEventIsTaggedWithTheRun(): void {
        $events = [];
        $client = $this->client($this->http([
            $this->toolCall('c1', 'plain'),
            $this->toolCall('c2', 'plain'),
            $this->text('synthesized'),
        ]), $events);

        $client->chat([new Message('user', 'go')], $this->options([$this->plain('plain')], [
            ChatOption::MAX_TOOL_ITERATIONS => 1,
            ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true,
        ]));

        $synthesis = $this->first($events, Status::FINAL_SYNTHESIS);
        $this->assertNotNull($synthesis);
        $this->assertArrayHasKey('run_id', $synthesis);
    }

    public function testSinkIsSharedByChildrenAndCopies(): void {
        $sink = new CallbackStatusEmitter(function (): void
        {
        });
        $root = RunContext::root(null, null, $sink);

        $this->assertSame($sink, $root->withToolCall('c')->getEventSink());
        $this->assertSame($sink, $root->child()->getEventSink());
    }

    // ---- the pieces ---------------------------------------------------------------

    public function testStreamingEventsCarryTheRunIdToo(): void {
        $events = [];
        $http = new FakeHttpClient();
        $http->addStreamingChunks($this->streamedToolCall('c1', 'plain'));
        $http->addStreamingChunks($this->streamedToolCall('c2', 'plain'));
        $http->addStreamingChunks($this->streamedText('synthesized'));
        $client = $this->client($http, $events);

        $client->streamChat(
            [new Message('user', 'go')],
            function (string $token): void
            {
            },
            null,
            null,
            $this->options([$this->plain('plain')], [
                ChatOption::MAX_TOOL_ITERATIONS => 1,
                ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true,
            ])
        );

        $statuses = array_column($events, 0);
        $this->assertContains(Status::FINAL_SYNTHESIS, $statuses);
        $this->assertContains(Status::TOOL_COMPLETED, $statuses);
        $this->assertCount(1, array_unique(array_column(array_column($events, 1), 'run_id')));
    }

    public function testTagKeepsKeysTheEventAlreadyHas(): void {
        $child = RunContext::root()->child('outer');

        $tagged = $child->tag(['agent' => 'called_agent', 'run_id' => 'own']);

        $this->assertSame('called_agent', $tagged['agent']);
        $this->assertSame('own', $tagged['run_id']);
        $this->assertSame(1, $tagged['depth']);
    }

    public function testTagOfANestedRunThatIsNotAnAgentHasNoAgentKey(): void {
        $child = RunContext::root()->withToolCall('c1')->child();

        $this->assertSame(['run_id' => $child->getRunId(), 'depth' => 1, 'parent_tool_call_id' => 'c1'], $child->tag([]));
    }

    public function testTagOfATopLevelRunIsOnlyTheRunId(): void {
        $run = RunContext::root();

        $this->assertSame(['a' => 1, 'run_id' => $run->getRunId()], $run->tag(['a' => 1]));
    }

    public function testTheAgentClientsOwnEmitterStillGetsItsEventsUntagged(): void {
        $parentEvents = [];
        $subEvents = [];
        $sub = $this->client($this->http([$this->text('billing answer')]), $subEvents);
        $agent = new AgentTool('billing', 'Billing', $sub, 'You handle billing.');
        $parent = $this->client($this->http([$this->toolCall('call_1', 'billing'), $this->text('final')]), $parentEvents);

        $parent->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertContains(Status::COMPLETED, array_column($subEvents, 0));

        foreach ($subEvents as [$status, $context]) {
            $this->assertArrayNotHasKey('run_id', $context, 'what the agent client emitted before runs existed is unchanged: '.$status);
            $this->assertArrayNotHasKey('depth', $context, $status);
        }
    }

    public function testTheNestedCompletedEventIsToldApartFromTheFinalOne(): void {
        $events = [];
        $sub = $this->client($this->http([$this->text('billing answer')]), $discard);
        $agent = new AgentTool('billing', 'Billing', $sub, 'You handle billing.');
        $parent = $this->client($this->http([$this->toolCall('call_1', 'billing'), $this->text('final')]), $events);

        $parent->chat([new Message('user', 'go')], $this->options([$agent]));

        $completed = array_values(array_filter($events, fn (array $e) => $e[0] === Status::COMPLETED));
        $this->assertCount(2, $completed);
        $this->assertSame(1, $completed[0][1]['depth'], 'the first completed belongs to the agent');
        $this->assertArrayNotHasKey('depth', $completed[1][1], 'the last completed is the top-level run');
    }

    public function testTwoRunsGetDifferentRunIds(): void {
        $events = [];
        $client = $this->client($this->http([$this->text('a'), $this->text('b')]), $events);

        $client->chat([new Message('user', 'a')]);
        $client->chat([new Message('user', 'b')]);

        $this->assertCount(2, array_unique(array_column(array_column($events, 1), 'run_id')));
    }

    private function client(FakeHttpClient $http, ?array &$events): OpenAIClient {
        $events = [];
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'test-key', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context) use (&$events): void
        {
            $events[] = [$status, $context];
        }));

        return $client;
    }

    // ---- helpers ------------------------------------------------------------------

    /**
     * @param array<int, array{0: string, 1: array}> $events
     *
     * @return array<string, mixed>|null
     */
    private function first(array $events, string $status): ?array {
        foreach ($events as [$s, $context]) {
            if ($s === $status) {
                return $context;
            }
        }

        return null;
    }

    /**
     * @param HttpResponse[] $responses
     */
    private function http(array $responses): FakeHttpClient {
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }

        return $http;
    }

    private function nestedChatTool(OpenAIClient $client, string $name, bool $passContext): ToolInterface {
        return new class($client, $name, $passContext) implements RunAwareToolInterface
        {
            public function __construct(private OpenAIClient $client, private string $name, private bool $passContext) {
            }

            public function execute(array $arguments): string|ToolResponse {
                return 'plain';
            }

            public function executeInRun(array $arguments, RunContext $run): string|ToolResponse {
                $options = $this->passContext ? [ChatOption::RUN_CONTEXT => $run->child()] : [];

                return $this->client->chat([new Message('user', 'nested')], $options)->getMessage()->getContent();
            }

            public function getDescription(): string {
                return 'Calls chat()';
            }

            public function getName(): string {
                return $this->name;
            }

            public function getParameters(): array {
                return ['type' => 'object', 'properties' => new \stdClass()];
            }
        };
    }

    /**
     * @param ToolInterface[] $tools
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function options(array $tools, array $extra = []): array {
        return array_merge([ChatOption::TOOLS => $tools, ChatOption::AUTO_EXECUTE_TOOLS => true], $extra);
    }

    private function plain(string $name): ToolInterface {
        return new Tool($name, 'Returns ok', ['type' => 'object', 'properties' => []], fn (): string => 'ok');
    }

    /**
     * @return string[]
     */
    private function streamedText(string $text): array {
        return [
            'data: '.json_encode(['model' => 'gpt-4o', 'choices' => [['delta' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => null]]])."\n\n",
            'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]])."\n\n",
            'data: [DONE]'."\n\n",
        ];
    }

    /**
     * @return string[]
     */
    private function streamedToolCall(string $id, string $name): array {
        return [
            'data: '.json_encode(['model' => 'gpt-4o', 'choices' => [['delta' => ['role' => 'assistant', 'tool_calls' => [['index' => 0, 'id' => $id, 'function' => ['name' => $name, 'arguments' => '{}']]]], 'finish_reason' => null]]])."\n\n",
            'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]])."\n\n",
            'data: [DONE]'."\n\n",
        ];
    }

    private function text(string $text): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
        ]));
    }

    private function toolCall(string $id, string $name, string $arguments = '{"task":"do it"}'): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $arguments]],
            ]], 'finish_reason' => 'tool_calls']],
        ]));
    }

    /**
     * @return array<int, array{0: string, 1: array}>
     */
    private function withDepth(array $events, int $depth): array {
        return array_values(array_filter($events, fn (array $e) => ($e[1]['depth'] ?? null) === $depth));
    }
}
