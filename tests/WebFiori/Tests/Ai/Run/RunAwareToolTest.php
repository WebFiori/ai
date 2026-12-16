<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\Cancellation\CancellationTokenSource;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\LazyTool;
use WebFiori\Ai\Tool\RunAwareToolInterface;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolInterface;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * How the tool loop hands the RunContext to tools, and how AgentTool and
 * LazyTool pass it on (ADR-0064).
 */
class RunAwareToolTest extends TestCase {
    public function testAgentToolPassesTheTokenOfTheRunToTheSubAgent(): void {
        $sub = new CapturingMockProvider('sub', 'ok');
        $agent = new AgentTool('billing', 'Billing agent', $sub, 'You handle billing.');
        $token = (new CancellationTokenSource())->getToken();

        $this->runChat(
            [$this->toolCallsResponse([['c1', 'billing']]), $this->textResponse('done')],
            [$agent],
            [ChatOption::CANCELLATION_TOKEN => $token]
        );

        $this->assertSame($token, $sub->lastOptions[ChatOption::CANCELLATION_TOKEN]);
    }

    // ---- AgentTool starts nested runs ----------------------------------------

    public function testAgentToolStartsAChildRunLinkedToTheCallingRun(): void {
        $sub = new CapturingMockProvider('sub', 'sub answer');
        $agent = new AgentTool('billing', 'Billing agent', $sub, 'You handle billing.');
        $probe = $this->probe('probe');

        $this->runChat([
            $this->toolCallsResponse([['call_p', 'probe'], ['call_agent', 'billing']]),
            $this->textResponse('done'),
        ], [$probe, $agent]);

        /** @var RunContext $child */
        $child = $sub->lastOptions[ChatOption::RUN_CONTEXT];
        $parent = $probe->runs[0];

        $this->assertInstanceOf(RunContext::class, $child);
        $this->assertSame(1, $child->getDepth());
        $this->assertSame('billing', $child->getAgent());
        $this->assertSame($parent->getRunId(), $child->getParentRunId());
        $this->assertSame('call_agent', $child->getParentToolCallId(), 'the child points at the call that started it');
        $this->assertSame($parent->getStats(), $child->getStats());
        $this->assertSame(1, $parent->getStats()->getAgentCalls());
    }

    public function testAgentToolWithoutATokenLeavesTheSubAgentOptionsWithoutOne(): void {
        $sub = new CapturingMockProvider('sub', 'ok');
        $agent = new AgentTool('billing', 'Billing agent', $sub, 'You handle billing.');

        $this->runChat([$this->toolCallsResponse([['c1', 'billing']]), $this->textResponse('done')], [$agent]);

        $this->assertArrayNotHasKey(ChatOption::CANCELLATION_TOKEN, $sub->lastOptions);
    }

    public function testChatOptionConstant(): void {
        $this->assertSame('run_context', ChatOption::RUN_CONTEXT);
    }

    public function testExecuteOutsideTheLoopRunsTheAgentAsATopLevelParent(): void {
        $sub = new CapturingMockProvider('sub', 'sub answer');
        $agent = new AgentTool('billing', 'Billing agent', $sub, 'You handle billing.');
        $token = (new CancellationTokenSource())->getToken();
        $agent->setCancellationToken($token);

        $result = $agent->execute(['task' => 'refund?']);

        $this->assertSame('sub answer', $result);
        $child = $sub->lastOptions[ChatOption::RUN_CONTEXT];
        $this->assertSame(1, $child->getDepth(), 'the agent is one level below the implicit root run');
        $this->assertNull($child->getParentToolCallId());
        $this->assertSame($token, $sub->lastOptions[ChatOption::CANCELLATION_TOKEN]);
    }

    // ---- LazyTool forwards the context ---------------------------------------

    public function testLazyToolForwardsTheRunToAWrappedRunAwareTool(): void {
        $probe = $this->probe('inner');
        $lazy = new LazyTool('lazy', 'Lazy', [], fn () => $probe);
        $run = RunContext::root()->withToolCall('c9');

        $result = $lazy->executeInRun(['x' => 1], $run);

        $this->assertSame('probe result', $result);
        $this->assertSame([$run], $probe->runs);
        $this->assertSame(0, $probe->plainCalls);
    }

    public function testLazyToolInsideTheLoopDeliversTheRunToAnAgentBehindIt(): void {
        $sub = new CapturingMockProvider('sub', 'ok');
        $agent = new AgentTool('billing', 'Billing agent', $sub, 'You handle billing.');
        $lazy = new LazyTool('billing', 'Billing agent', $agent->getParameters(), fn () => $agent);

        $this->runChat([$this->toolCallsResponse([['c1', 'billing']]), $this->textResponse('done')], [$lazy]);

        $this->assertSame(1, $sub->lastOptions[ChatOption::RUN_CONTEXT]->getDepth(), 'the nested run must be tracked through the wrapper');
        $this->assertSame('c1', $sub->lastOptions[ChatOption::RUN_CONTEXT]->getParentToolCallId());
    }

    public function testLazyToolUsesExecuteForAWrappedToolThatIsNotRunAware(): void {
        $inner = new Tool('inner', 'Inner', ['type' => 'object', 'properties' => []], fn (array $a): string => 'plain '.json_encode($a));
        $lazy = new LazyTool('lazy', 'Lazy', [], fn () => $inner);

        $this->assertSame('plain {"x":1}', $lazy->executeInRun(['x' => 1], RunContext::root()));
    }

    public function testLazyToolUsesTheHandlerWhenTheFactoryReturnsACallable(): void {
        $lazy = new LazyTool('lazy', 'Lazy', [], fn () => fn (array $a): string => 'handled '.$a['n']);

        $this->assertSame('handled 5', $lazy->executeInRun(['n' => 5], RunContext::root()));
    }
    // ---- the loop chooses execute() or executeInRun() -------------------------

    public function testLoopCallsExecuteInRunOnRunAwareToolsAndNotExecute(): void {
        $probe = $this->probe('probe');

        $this->runChat([$this->toolCallsResponse([['c1', 'probe']]), $this->textResponse('done')], [$probe]);

        $this->assertSame(1, $probe->inRunCalls);
        $this->assertSame(0, $probe->plainCalls, 'execute() must not be called on a run-aware tool');
    }

    public function testLoopCallsExecuteOnToolsThatAreNotRunAware(): void {
        $calls = 0;
        $plain = new Tool('plain', 'Plain', ['type' => 'object', 'properties' => []], function () use (&$calls): string
        {
            $calls++;

            return 'ok';
        });
        $this->assertNotInstanceOf(RunAwareToolInterface::class, $plain);

        $this->runChat([$this->toolCallsResponse([['c1', 'plain']]), $this->textResponse('done')], [$plain]);

        $this->assertSame(1, $calls);
    }

    public function testRunContextOptionIsUsedAsTheContextOfTheRun(): void {
        $probe = $this->probe('probe');
        $outer = RunContext::root()->withToolCall('outer_call')->child('outer_agent');

        $this->runChat(
            [$this->toolCallsResponse([['c1', 'probe']]), $this->textResponse('done')],
            [$probe],
            [ChatOption::RUN_CONTEXT => $outer]
        );

        $seen = $probe->runs[0];
        $this->assertSame($outer->getRunId(), $seen->getRunId());
        $this->assertSame(1, $seen->getDepth());
        $this->assertSame('outer_agent', $seen->getAgent());
        $this->assertSame('outer_call', $seen->getParentToolCallId());
        $this->assertSame('c1', $seen->getToolCallId());
    }

    public function testRunContextOptionThatIsNotAContextIsIgnored(): void {
        $probe = $this->probe('probe');

        $this->runChat(
            [$this->toolCallsResponse([['c1', 'probe']]), $this->textResponse('done')],
            [$probe],
            [ChatOption::RUN_CONTEXT => 'not a context']
        );

        $this->assertSame(0, $probe->runs[0]->getDepth(), 'a bad value must fall back to a new top-level run');
    }

    public function testSameAgentInstanceNestedInsideItselfKeepsEachRunsOwnContext(): void {
        $token = (new CancellationTokenSource())->getToken();
        $seen = [];
        $agent = null;

        // The provider of the agent calls the same AgentTool again once, from inside
        // its own run, the way an agent that can call itself would.
        $provider = new class('recursive', 'x') extends CapturingMockProvider
        {
            public $onChat;

            public function chat(array $messages, array $options = []): ChatResponse {
                ($this->onChat)($options);

                return parent::chat($messages, $options);
            }
        };
        $agent = new AgentTool('loop', 'Calls itself', $provider, 'You loop.');
        $provider->onChat = function (array $options) use (&$seen, $agent): void
        {
            $seen[] = $options;

            if (count($seen) === 1) {
                $agent->executeInRun(['task' => 'inner'], $options[ChatOption::RUN_CONTEXT]->withToolCall('inner_call'));
            }
        };

        $root = RunContext::root($token)->withToolCall('outer_call');
        $agent->executeInRun(['task' => 'outer'], $root);

        $this->assertCount(2, $seen);
        $this->assertSame(1, $seen[0][ChatOption::RUN_CONTEXT]->getDepth());
        $this->assertSame(2, $seen[1][ChatOption::RUN_CONTEXT]->getDepth());
        $this->assertSame($token, $seen[0][ChatOption::CANCELLATION_TOKEN]);
        $this->assertSame($token, $seen[1][ChatOption::CANCELLATION_TOKEN], 'the inner run must not clear the outer run\'s token');
        $this->assertSame(2, $root->getStats()->getAgentCalls());
        $this->assertSame(
            $seen[0][ChatOption::RUN_CONTEXT]->getRunId(),
            $seen[1][ChatOption::RUN_CONTEXT]->getParentRunId()
        );
        $this->assertSame('inner_call', $seen[1][ChatOption::RUN_CONTEXT]->getParentToolCallId());
    }

    public function testStreamingLoopAlsoPassesTheRunContext(): void {
        $probe = $this->probe('probe');
        $outer = RunContext::root()->child('streaming_agent');
        $client = new FakeHttpClient();
        $client->addStreamingChunks($this->streamedToolCall('call_s', 'probe'));
        $client->addStreamingChunks($this->streamedText('done'));

        $completed = null;
        $this->client($client)->streamChat(
            [new Message('user', 'go')],
            function (string $token): void
            {
            },
            function ($response) use (&$completed): void
            {
                $completed = $response;
            },
            null,
            [ChatOption::TOOLS => [$probe], ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::RUN_CONTEXT => $outer]
        );

        $this->assertNotNull($completed);
        $this->assertSame(1, $probe->inRunCalls);
        $this->assertSame($outer->getRunId(), $probe->runs[0]->getRunId());
        $this->assertSame('call_s', $probe->runs[0]->getToolCallId());
    }

    public function testStreamingLoopCreatesATopLevelRunWhenNoneIsGiven(): void {
        $probe = $this->probe('probe');
        $client = new FakeHttpClient();
        $client->addStreamingChunks($this->streamedToolCall('call_s', 'probe'));
        $client->addStreamingChunks($this->streamedText('done'));

        $this->client($client)->streamChat(
            [new Message('user', 'go')],
            function (string $token): void
            {
            },
            null,
            null,
            [ChatOption::TOOLS => [$probe], ChatOption::AUTO_EXECUTE_TOOLS => true]
        );

        $this->assertSame(0, $probe->runs[0]->getDepth());
    }

    public function testToolCallsOfOneRunShareTheRunIdAndAreTopLevel(): void {
        $probe = $this->probe('probe');

        $this->runChat([
            $this->toolCallsResponse([['c1', 'probe']]),
            $this->toolCallsResponse([['c2', 'probe']]),
            $this->textResponse('done'),
        ], [$probe]);

        $this->assertCount(2, $probe->runs);
        $this->assertSame($probe->runs[0]->getRunId(), $probe->runs[1]->getRunId(), 'all iterations belong to one run');
        $this->assertSame(0, $probe->runs[0]->getDepth());
        $this->assertNull($probe->runs[0]->getAgent());
    }

    public function testToolReceivesTheCancellationTokenOfTheRun(): void {
        $probe = $this->probe('probe');
        $token = (new CancellationTokenSource())->getToken();

        $this->runChat(
            [$this->toolCallsResponse([['c1', 'probe']]), $this->textResponse('done')],
            [$probe],
            [ChatOption::CANCELLATION_TOKEN => $token]
        );

        $this->assertSame($token, $probe->runs[0]->getCancellationToken());
    }

    public function testToolReceivesTheToolCallIdOfItsOwnCall(): void {
        $probe = $this->probe('probe');

        $this->runChat([
            $this->toolCallsResponse([['call_a', 'probe'], ['call_b', 'probe']]),
            $this->textResponse('done'),
        ], [$probe]);

        $this->assertSame(['call_a', 'call_b'], array_map(fn (RunContext $r) => $r->getToolCallId(), $probe->runs));
    }

    public function testTwoSeparateChatCallsAreSeparateRuns(): void {
        $probe = $this->probe('probe');

        $this->runChat([$this->toolCallsResponse([['c1', 'probe']]), $this->textResponse('one')], [$probe]);
        $this->runChat([$this->toolCallsResponse([['c1', 'probe']]), $this->textResponse('two')], [$probe]);

        $this->assertNotSame($probe->runs[0]->getRunId(), $probe->runs[1]->getRunId());
    }

    // ---- helpers --------------------------------------------------------------

    private function client(FakeHttpClient $http): OpenAIClient {
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'test-key', model: 'gpt-4o'));
        $client->setHttpClient($http);

        return $client;
    }

    /**
     * A tool that records the contexts it is called with.
     */
    private function probe(string $name): ToolInterface {
        return new class($name) implements RunAwareToolInterface
        {
            public int $inRunCalls = 0;
            public int $plainCalls = 0;
            /** @var RunContext[] */
            public array $runs = [];

            public function __construct(private string $name) {
            }

            public function execute(array $arguments): string|ToolResponse {
                $this->plainCalls++;

                return 'plain result';
            }

            public function executeInRun(array $arguments, RunContext $run): string|ToolResponse {
                $this->inRunCalls++;
                $this->runs[] = $run;

                return 'probe result';
            }

            public function getDescription(): string {
                return 'Probe';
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
     * @param HttpResponse[] $responses
     * @param ToolInterface[] $tools
     * @param array<string, mixed> $options
     */
    private function runChat(array $responses, array $tools, array $options = []): ChatResponse {
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }

        return $this->client($http)->chat(
            [new Message('user', 'go')],
            array_merge([ChatOption::TOOLS => $tools, ChatOption::AUTO_EXECUTE_TOOLS => true], $options)
        );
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

    private function textResponse(string $text): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
        ]));
    }

    /**
     * @param array<int, array{0: string, 1: string}> $calls Pairs of tool call id and tool name.
     */
    private function toolCallsResponse(array $calls): HttpResponse {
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
