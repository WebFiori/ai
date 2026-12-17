<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\CostResult;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\PricingConfig;
use WebFiori\Ai\Provider\Fallback\FallbackProvider;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Tool\AgentProfile;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolInterface;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Ai\Usage;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * Nested agent runs are reported to the top-level run: what each cost and what
 * each did (ADR-0064, issue #217).
 */
class NestedRunReportingTest extends TestCase {
    public function testAFailedAgentRunIsReportedWithTheUsageItAlreadySpent(): void {
        $sub = $this->http();
        $sub->addResponse($this->toolCall('s1', 'lookup', 50, 5));
        $sub->addResponse(new HttpResponse(500, [], json_encode(['error' => ['message' => 'upstream is down']])));
        $agent = $this->agent('billing', $sub, [$this->okTool('lookup')]);
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 100, 10));
        $parent->addResponse($this->text('I could not ask billing', 200, 20));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertSame('I could not ask billing', $response->getMessage()->getContent(), 'the parent run continues after the agent failed');
        $toolResultSentBack = json_decode($parent->getRequests()[1]->getBody(), true)['messages'][2];
        $this->assertSame('tool', $toolResultSentBack['role']);
        $this->assertStringContainsString('upstream is down', $toolResultSentBack['content'], 'the failure must reach the parent model as a tool error');
        $this->assertCount(1, $response->getNestedRuns());
        $run = $response->getNestedRuns()[0];
        $this->assertSame('billing', $run->getAgent());
        $this->assertNotNull($run->getError());
        $this->assertStringContainsString('upstream is down', $run->getError());
        $this->assertSame('', $run->getModel(), 'no response, so no model');
        $this->assertEquals(new Usage(50, 5), $run->getUsage(), 'the request that succeeded before the failure');
        $this->assertSame(2, $run->getRequestCount(), 'the failed request was sent too');
        $this->assertSame([['name' => 'lookup', 'ok' => true]], $run->getToolCalls());
        $this->assertEquals(new Usage(350, 35), $response->getTotalUsage(), 'the failed run still counts');
    }

    public function testAFailedAgentRunStillReportsWhatItsRequestsCost(): void {
        $sub = $this->http();
        $sub->addResponse($this->toolCall('s1', 'lookup', 50, 5));
        $sub->addResponse(new HttpResponse(500, [], json_encode(['error' => ['message' => 'down']])));
        $subClient = $this->client($sub);
        $subClient->setPricing(new PricingConfig(['gpt-4o' => ['input' => 1.0, 'output' => 4.0]]));
        $agent = new AgentTool('billing', 'Billing', $subClient, new AgentProfile(identity: 'x', tools: [$this->okTool('lookup')]));
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 1, 1));
        $parent->addResponse($this->text('final', 1, 1));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertNotNull($response->getNestedRuns()[0]->getError());
        $this->assertEqualsWithDelta(0.00007, $response->getNestedRuns()[0]->getCost()->getTotal(), 1e-12);
    }

    public function testAFailureAfterSeveralRequestsCountsAllOfThem(): void {
        $sub = $this->http();
        $sub->addResponse($this->toolCall('s1', 'lookup', 50, 5));
        $sub->addResponse($this->toolCall('s2', 'lookup', 60, 6));
        $sub->addResponse(new HttpResponse(500, [], json_encode(['error' => ['message' => 'late failure']])));
        $agent = $this->agent('billing', $sub, [$this->okTool('lookup')]);
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 1, 1));
        $parent->addResponse($this->text('final', 1, 1));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$agent]));

        $run = $response->getNestedRuns()[0];
        $this->assertEquals(new Usage(110, 11), $run->getUsage());
        $this->assertSame(3, $run->getRequestCount());
        $this->assertCount(2, $run->getToolCalls());
    }

    public function testAgentBehindAFallbackProviderIsTrackedLikeAnyOther(): void {
        $sub = $this->http();
        $sub->addResponse($this->text('billing answer', 70, 7));
        $agent = new AgentTool('billing', 'Billing', new FallbackProvider([$this->client($sub)]), 'You handle billing.');
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 100, 10));
        $parent->addResponse($this->text('final', 200, 20));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$agent]));

        $run = $response->getNestedRuns()[0];
        $this->assertSame(1, $run->getRequestCount(), 'the wrapper must pass the run context on');
        $this->assertEquals(new Usage(70, 7), $run->getUsage());
    }
    public function testAnAgentBehindAProviderThatDoesNotRecordRunsReportsNoRequests(): void {
        $agent = new AgentTool('custom', 'Custom', new CapturingMockProvider('custom', 'x'), 'You are custom.');
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'custom', 10, 1));
        $parent->addResponse($this->text('final', 10, 1));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$agent]));

        $run = $response->getNestedRuns()[0];
        $this->assertSame(0, $run->getRequestCount());
        $this->assertSame([], $run->getToolCalls());
        $this->assertNull($run->getUsage());
        $this->assertEquals(new Usage(20, 2), $response->getTotalUsage(), 'a run without usage adds nothing');
    }

    public function testAnAgentOnACustomProviderFallsBackToTheCostOfItsResponse(): void {
        $provider = new class('custom', 'x') extends CapturingMockProvider
        {
            public function chat(array $messages, array $options = []): ChatResponse {
                $response = parent::chat($messages, $options);
                $response->setCost(new CostResult(0.5, 0.25, 'custom-model'));

                return $response;
            }
        };
        $agent = new AgentTool('custom', 'Custom', $provider, 'You are custom.');
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'custom', 1, 1));
        $parent->addResponse($this->text('final', 1, 1));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertEqualsWithDelta(0.75, $response->getNestedRuns()[0]->getCost()->getTotal(), 1e-12);
    }

    public function testAnAgentWithoutPricingReportsNoCostAndTheTotalIsTheParents(): void {
        $sub = $this->http();
        $sub->addResponse($this->text('billing answer', 70, 7));
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 100, 10));
        $parent->addResponse($this->text('final', 200, 20));
        $parentClient = $this->client($parent);
        $parentClient->setPricing(new PricingConfig(['gpt-4o' => ['input' => 2.0, 'output' => 8.0]]));

        $response = $parentClient->chat([new Message('user', 'go')], $this->options([$this->agent('billing', $sub)]));

        $this->assertNull($response->getNestedRuns()[0]->getCost());
        $this->assertEqualsWithDelta($response->getCost()->getTotal(), $response->getTotalCost()->getTotal(), 1e-12);
    }

    public function testASuccessfulAgentRunHasNoError(): void {
        $sub = $this->http();
        $sub->addResponse($this->text('ok', 1, 1));
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 1, 1));
        $parent->addResponse($this->text('final', 1, 1));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$this->agent('billing', $sub)]));

        $this->assertNull($response->getNestedRuns()[0]->getError());
    }

    public function testEachAgentRunIsPricedByTheProviderThatRanIt(): void {
        $sub = $this->http();
        $sub->addResponse($this->toolCall('s1', 'lookup', 50, 5));
        $sub->addResponse($this->text('billing answer', 70, 7));
        $subClient = $this->client($sub);
        $subClient->setPricing(new PricingConfig(['gpt-4o' => ['input' => 1.0, 'output' => 4.0]]));
        $agent = new AgentTool('billing', 'Billing', $subClient, new AgentProfile(identity: 'You handle billing.', tools: [$this->okTool('lookup')]));
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 100, 10));
        $parent->addResponse($this->text('final', 200, 20));
        $parentClient = $this->client($parent);
        $parentClient->setPricing(new PricingConfig(['gpt-4o' => ['input' => 2.0, 'output' => 8.0]]));

        $response = $parentClient->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertEqualsWithDelta(0.00084, $response->getCost()->getTotal(), 1e-12, 'getCost() is the parent\'s own 300/30 tokens');
        $this->assertEqualsWithDelta(0.000168, $response->getNestedRuns()[0]->getCost()->getTotal(), 1e-12, 'the agent\'s 120/12 tokens at its own prices');
        $this->assertEqualsWithDelta(0.001008, $response->getTotalCost()->getTotal(), 1e-12);
    }

    public function testEveryAgentCallGetsItsOwnResultInCallOrder(): void {
        $subA = $this->http();
        $subA->addResponse($this->text('a1', 10, 1));
        $subA->addResponse($this->text('a2', 20, 2));
        $subB = $this->http();
        $subB->addResponse($this->text('b1', 30, 3));
        $parent = $this->http();
        $parent->addResponse($this->toolCalls([['p1', 'agent_a'], ['p2', 'agent_b'], ['p3', 'agent_a']], 5, 5));
        $parent->addResponse($this->text('final', 5, 5));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([
            $this->agent('agent_a', $subA),
            $this->agent('agent_b', $subB),
        ]));

        $runs = $response->getNestedRuns();
        $this->assertSame(['agent_a', 'agent_b', 'agent_a'], array_map(fn (RunResult $r) => $r->getAgent(), $runs));
        $this->assertEquals(new Usage(10, 1), $runs[0]->getUsage());
        $this->assertEquals(new Usage(30, 3), $runs[1]->getUsage());
        $this->assertEquals(new Usage(20, 2), $runs[2]->getUsage());
        $this->assertEquals(new Usage(70, 16), $response->getTotalUsage(), 'own 10/10 plus 60/6 from the agents');
    }

    public function testGetUsageStaysTheParentsOwnAndTotalUsageAddsTheAgent(): void {
        $sub = $this->http();
        $sub->addResponse($this->text('billing answer', 70, 7));
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 100, 10));
        $parent->addResponse($this->text('final', 200, 20));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$this->agent('billing', $sub)]));

        $this->assertEquals(new Usage(300, 30), $response->getUsage());
        $this->assertEquals(new Usage(370, 37), $response->getTotalUsage());
    }
    // ---- the result of one agent run -------------------------------------------

    public function testNestedRunIsReportedWithItsOwnUsageRequestsAndTools(): void {
        $sub = $this->http();
        $sub->addResponse($this->toolCall('s1', 'lookup', 50, 5));
        $sub->addResponse($this->text('billing answer', 70, 7));
        $agent = $this->agent('billing', $sub, [$this->okTool('lookup')]);
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 100, 10));
        $parent->addResponse($this->text('final', 200, 20));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertSame('final', $response->getMessage()->getContent());
        $this->assertCount(1, $response->getNestedRuns());
        $run = $response->getNestedRuns()[0];
        $this->assertSame('billing', $run->getAgent());
        $this->assertSame('gpt-4o', $run->getModel());
        $this->assertEquals(new Usage(120, 12), $run->getUsage(), 'both requests of the agent, summed');
        $this->assertSame(2, $run->getRequestCount());
        $this->assertSame([['name' => 'lookup', 'ok' => true]], $run->getToolCalls());
        $this->assertGreaterThanOrEqual(0, $run->getDurationMs());
    }

    public function testOutcomesOfToolsInsideAnAgentAreRecorded(): void {
        $failing = new Tool('boom', 'Throws', ['type' => 'object', 'properties' => []], function (): string
        {
            throw new \RuntimeException('broken');
        });
        $returningError = new Tool('soft', 'Returns an error', ['type' => 'object', 'properties' => []], fn (): ToolResponse => ToolResponse::error('nope'));
        $sub = $this->http();
        $sub->addResponse($this->toolCalls([['s1', 'boom'], ['s2', 'soft'], ['s3', 'ok_tool'], ['s4', 'missing']], 1, 1));
        $sub->addResponse($this->text('done', 1, 1));
        $agent = $this->agent('worker', $sub, [$failing, $returningError, $this->okTool('ok_tool')]);
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'worker', 1, 1));
        $parent->addResponse($this->text('final', 1, 1));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertSame([
            ['name' => 'boom', 'ok' => false],
            ['name' => 'soft', 'ok' => false],
            ['name' => 'ok_tool', 'ok' => true],
            ['name' => 'missing', 'ok' => false],
        ], $response->getNestedRuns()[0]->getToolCalls());
    }

    // ---- only the top-level run reports ---------------------------------------

    public function testResponseOfANestedRunCarriesNoNestedRuns(): void {
        $stats = RunContext::root()->getStats();
        $stats->addResult(new RunResult('earlier', 'm', null, 1, [], 1));
        $top = RunContext::root(null, $stats);
        $http = $this->http();
        $http->addResponse($this->text('top', 1, 1));
        $http->addResponse($this->text('nested', 1, 1));
        $client = $this->client($http);

        $topResponse = $client->chat([new Message('user', 'a')], [ChatOption::RUN_CONTEXT => $top]);
        $nestedResponse = $client->chat([new Message('user', 'b')], [ChatOption::RUN_CONTEXT => $top->child('x')]);

        $this->assertCount(1, $topResponse->getNestedRuns());
        $this->assertSame([], $nestedResponse->getNestedRuns());
    }

    public function testResultsOfAgentsNestedMoreThanOneLevelAreFlatAndNotCountedTwice(): void {
        $inner = $this->http();
        $inner->addResponse($this->text('inner answer', 5, 1));
        $middle = $this->http();
        $middle->addResponse($this->toolCall('m1', 'inner_agent', 20, 2));
        $middle->addResponse($this->text('middle answer', 30, 3));
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'middle_agent', 100, 10));
        $parent->addResponse($this->text('final', 200, 20));
        $innerAgent = $this->agent('inner_agent', $inner);
        $middleAgent = $this->agent('middle_agent', $middle, [$innerAgent]);

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$middleAgent]));

        $runs = $response->getNestedRuns();
        $this->assertSame(['inner_agent', 'middle_agent'], array_map(fn (RunResult $r) => $r->getAgent(), $runs), 'a run is reported when it finishes');
        $this->assertEquals(new Usage(5, 1), $runs[0]->getUsage());
        $this->assertEquals(new Usage(50, 5), $runs[1]->getUsage(), 'the middle agent reports only its own two requests');
        $this->assertSame([['name' => 'inner_agent', 'ok' => true]], $runs[1]->getToolCalls());
        $this->assertEquals(new Usage(355, 36), $response->getTotalUsage());
    }

    public function testRunWithoutAgentsHasNoNestedRuns(): void {
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'plain', 10, 1));
        $parent->addResponse($this->text('final', 10, 1));

        $response = $this->client($parent)->chat([new Message('user', 'go')], $this->options([$this->okTool('plain')]));

        $this->assertSame([], $response->getNestedRuns());
        $this->assertEquals($response->getUsage(), $response->getTotalUsage());
    }

    // ---- streaming --------------------------------------------------------------

    public function testStreamingCompletionCarriesNestedRunsAndTotalUsage(): void {
        $sub = $this->http();
        $sub->addResponse($this->text('billing answer', 70, 7));
        $parent = $this->http();
        $parent->addStreamingChunks($this->streamedToolCall('p1', 'billing', 100, 10));
        $parent->addStreamingChunks($this->streamedText('final', 200, 20));

        $completed = null;
        $this->client($parent)->streamChat(
            [new Message('user', 'go')],
            function (string $token): void
            {
            },
            function ($response) use (&$completed): void
            {
                $completed = $response;
            },
            null,
            $this->options([$this->agent('billing', $sub)])
        );

        $this->assertInstanceOf(ChatResponse::class, $completed);
        $this->assertCount(1, $completed->getNestedRuns());
        $this->assertSame('billing', $completed->getNestedRuns()[0]->getAgent());
        $this->assertEquals(new Usage(300, 30), $completed->getUsage());
        $this->assertEquals(new Usage(370, 37), $completed->getTotalUsage());
    }

    public function testStreamingCompletionCarriesResultsAlreadyInTheSharedStats(): void {
        $stats = RunContext::root()->getStats();
        $stats->addResult(new RunResult('earlier', 'm', new Usage(5, 1), 1, [], 1));
        $http = $this->http();
        $http->addStreamingChunks($this->streamedText('done', 10, 2));

        $completed = null;
        $this->client($http)->streamChat(
            [new Message('user', 'go')],
            function (string $token): void
            {
            },
            function ($response) use (&$completed): void
            {
                $completed = $response;
            },
            null,
            $this->options([$this->okTool('plain')], [ChatOption::RUN_CONTEXT => RunContext::root(null, $stats)])
        );

        $this->assertSame(['earlier'], array_map(fn (RunResult $r) => $r->getAgent(), $completed->getNestedRuns()));
        $this->assertEquals(new Usage(15, 3), $completed->getTotalUsage());
    }

    public function testStreamingSynthesisUsageIncludesTheCappedTurnAndEarlierTurns(): void {
        $http = $this->http();
        $http->addStreamingChunks($this->streamedToolCall('c1', 'plain', 1, 1));
        $http->addStreamingChunks($this->streamedToolCall('c2', 'plain', 2, 2));
        $http->addStreamingChunks($this->streamedText('synthesized', 3, 3));

        $completed = null;
        $this->client($http)->streamChat(
            [new Message('user', 'go')],
            function (string $token): void
            {
            },
            function ($response) use (&$completed): void
            {
                $completed = $response;
            },
            null,
            $this->options([$this->okTool('plain')], [
                ChatOption::MAX_TOOL_ITERATIONS => 1,
                ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true,
            ])
        );

        $this->assertSame('synthesized', $completed->getMessage()->getContent());
        $this->assertEquals(new Usage(6, 6), $completed->getUsage(), 'all three requests, not only the synthesis');
    }

    public function testStreamingTraceCountsEveryTurnAndTheSynthesis(): void {
        $run = RunContext::root();
        $http = $this->http();
        $http->addStreamingChunks($this->streamedToolCall('c1', 'plain', 1, 1));
        $http->addStreamingChunks($this->streamedToolCall('c2', 'plain', 1, 1));
        $http->addStreamingChunks($this->streamedText('synthesized', 1, 1));

        $this->client($http)->streamChat(
            [new Message('user', 'go')],
            function (string $token): void
            {
            },
            null,
            null,
            $this->options([$this->okTool('plain')], [
                ChatOption::RUN_CONTEXT => $run,
                ChatOption::MAX_TOOL_ITERATIONS => 1,
                ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true,
            ])
        );

        $this->assertSame(3, $run->getTrace()->getRequestCount());
        $this->assertSame([['name' => 'plain', 'ok' => true]], $run->getTrace()->getToolCalls());
    }

    public function testStreamingWithoutAgentsKeepsTheResponseUsageAsIs(): void {
        $http = $this->http();
        $http->addStreamingChunks($this->streamedToolCall('c1', 'plain', 1, 1));
        $http->addStreamingChunks($this->streamedText('done', 2, 2));

        $completed = null;
        $this->client($http)->streamChat(
            [new Message('user', 'go')],
            function (string $token): void
            {
            },
            function ($response) use (&$completed): void
            {
                $completed = $response;
            },
            null,
            $this->options([$this->okTool('plain')])
        );

        $this->assertSame([], $completed->getNestedRuns());
        $this->assertEquals(new Usage(3, 3), $completed->getUsage(), 'the earlier turn and the final turn');
    }

    public function testTotalCostIsNullWhenAnAgentIsPricedInAnotherCurrency(): void {
        $sub = $this->http();
        $sub->addResponse($this->text('billing answer', 70, 7));
        $subClient = $this->client($sub);
        $subClient->setPricing(new PricingConfig(['gpt-4o' => ['input' => 1.0, 'output' => 4.0]], 'EUR'));
        $agent = new AgentTool('billing', 'Billing', $subClient, 'You handle billing.');
        $parent = $this->http();
        $parent->addResponse($this->toolCall('p1', 'billing', 100, 10));
        $parent->addResponse($this->text('final', 200, 20));
        $parentClient = $this->client($parent);
        $parentClient->setPricing(new PricingConfig(['gpt-4o' => ['input' => 2.0, 'output' => 8.0]]));

        $response = $parentClient->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertNull($response->getTotalCost());
        $this->assertSame('EUR', $response->getNestedRuns()[0]->getCost()->getCurrency());
        $this->assertSame('USD', $response->getCost()->getCurrency());
    }

    // ---- the trace of a run -----------------------------------------------------

    public function testTraceCountsEveryRequestOfTheToolLoop(): void {
        $run = RunContext::root();
        $http = $this->http();
        $http->addResponse($this->toolCall('c1', 'plain', 1, 1));
        $http->addResponse($this->toolCall('c2', 'plain', 1, 1));
        $http->addResponse($this->text('done', 1, 1));

        $this->client($http)->chat([new Message('user', 'go')], $this->options([$this->okTool('plain')], [ChatOption::RUN_CONTEXT => $run]));

        $this->assertSame(3, $run->getTrace()->getRequestCount());
        $this->assertSame([['name' => 'plain', 'ok' => true], ['name' => 'plain', 'ok' => true]], $run->getTrace()->getToolCalls());
    }

    public function testTraceCountsTheFinalSynthesisRequest(): void {
        $run = RunContext::root();
        $http = $this->http();
        $http->addResponse($this->toolCall('c1', 'plain', 1, 1));
        $http->addResponse($this->toolCall('c2', 'plain', 1, 1));
        $http->addResponse($this->text('synthesized', 1, 1));

        $response = $this->client($http)->chat([new Message('user', 'go')], $this->options([$this->okTool('plain')], [
            ChatOption::RUN_CONTEXT => $run,
            ChatOption::MAX_TOOL_ITERATIONS => 1,
            ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true,
        ]));

        $this->assertSame('synthesized', $response->getMessage()->getContent());
        $this->assertSame(3, $run->getTrace()->getRequestCount(), 'initial, one loop round and the synthesis');
        $this->assertCount(1, $run->getTrace()->getToolCalls());
    }

    public function testTraceOfAPlainChatIsOneRequestAndNoTools(): void {
        $run = RunContext::root();
        $http = $this->http();
        $http->addResponse($this->text('hi', 1, 1));

        $this->client($http)->chat([new Message('user', 'hi')], [ChatOption::RUN_CONTEXT => $run]);

        $this->assertSame(1, $run->getTrace()->getRequestCount());
        $this->assertSame([], $run->getTrace()->getToolCalls());
    }

    public function testTraceUsageCoversTheSynthesisRequestToo(): void {
        $run = RunContext::root();
        $http = $this->http();
        $http->addResponse($this->toolCall('c1', 'plain', 1, 1));
        $http->addResponse($this->toolCall('c2', 'plain', 2, 2));
        $http->addResponse($this->text('synthesized', 3, 3));

        $this->client($http)->chat([new Message('user', 'go')], $this->options([$this->okTool('plain')], [
            ChatOption::RUN_CONTEXT => $run,
            ChatOption::MAX_TOOL_ITERATIONS => 1,
            ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true,
        ]));

        $this->assertEquals(new Usage(6, 6), $run->getTrace()->getUsage());
    }

    // ---- helpers ------------------------------------------------------------------

    private function agent(string $name, FakeHttpClient $http, array $tools = []): AgentTool {
        return new AgentTool(
            $name,
            'Agent '.$name,
            $this->client($http),
            new AgentProfile(identity: 'You are '.$name.'.', tools: $tools)
        );
    }

    private function client(FakeHttpClient $http): OpenAIClient {
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'test-key', model: 'gpt-4o'));
        $client->setHttpClient($http);

        return $client;
    }

    private function http(): FakeHttpClient {
        return new FakeHttpClient();
    }

    private function okTool(string $name): ToolInterface {
        return new Tool($name, 'Returns ok', ['type' => 'object', 'properties' => []], fn (): string => 'ok');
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

    /**
     * @return string[]
     */
    private function streamedText(string $text, int $prompt, int $completion): array {
        return [
            'data: '.json_encode(['model' => 'gpt-4o', 'choices' => [['delta' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => null]]])."\n\n",
            'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]])."\n\n",
            $this->usageChunk($prompt, $completion),
            'data: [DONE]'."\n\n",
        ];
    }

    /**
     * @return string[]
     */
    private function streamedToolCall(string $id, string $name, int $prompt, int $completion): array {
        return [
            'data: '.json_encode(['model' => 'gpt-4o', 'choices' => [['delta' => ['role' => 'assistant', 'tool_calls' => [['index' => 0, 'id' => $id, 'function' => ['name' => $name, 'arguments' => '{"task":"do it"}']]]], 'finish_reason' => null]]])."\n\n",
            'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]])."\n\n",
            $this->usageChunk($prompt, $completion),
            'data: [DONE]'."\n\n",
        ];
    }

    private function text(string $text, int $prompt, int $completion): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion],
        ]));
    }

    private function toolCall(string $id, string $name, int $prompt, int $completion): HttpResponse {
        return $this->toolCalls([[$id, $name]], $prompt, $completion);
    }

    /**
     * @param array<int, array{0: string, 1: string}> $calls Pairs of tool call id and tool name.
     */
    private function toolCalls(array $calls, int $prompt, int $completion): HttpResponse {
        $toolCalls = [];

        foreach ($calls as [$id, $name]) {
            $toolCalls[] = ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{"task":"do it"}']];
        }

        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls], 'finish_reason' => 'tool_calls']],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion],
        ]));
    }

    private function usageChunk(int $prompt, int $completion): string {
        return 'data: '.json_encode(['choices' => [], 'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion]])."\n\n";
    }
}
