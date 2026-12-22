<?php

namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Run\RunStats;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * The time budget in nested agent runs (ADR-0067 section 4, #238).
 */
class TimeBudgetNestedTest extends TestCase {
    private float $now = 0.0;
    /** @var array<int, array{0: string, 1: array}> */
    private array $events = [];

    public function testAnAgentCallIsSkippedWhenTheBudgetIsSpent(): void {
        $sub = new CapturingMockProvider('sub', 'agent says hi');
        $agent = new AgentTool('billing', 'Billing', $sub, 'x');
        [$parent, $http] = $this->client([$this->toolCalls([['c1', 'slow'], ['c2', 'billing']], 'Checking.'), $this->text('Answer without the agent.')]);

        $response = $parent->chat([new Message('user', 'Hi')], $this->options([$this->slow(), $agent], 10.0));

        $this->assertSame(0, $sub->callCount, 'the agent did not start');
        $this->assertSame([], $this->eventsOf(Status::AGENT_STARTED));
        $limit = $this->eventsOf(Status::AGENT_LIMIT_REACHED);
        $this->assertCount(1, $limit);
        $this->assertSame('billing', $limit[0]['agent']);
        $this->assertSame('c2', $limit[0]['tool_call_id']);
        $this->assertSame('time', $limit[0]['limit']);
        $this->assertSame(10.0, $limit[0]['max']);
        $result = json_decode($http->getRequests()[1]->getBody(), true)['messages'][3];
        $this->assertSame('c2', $result['tool_call_id']);
        $this->assertSame('Agent "billing" was not run: the time limit of 10 second(s) was reached. Answer with the information you have.', $result['content']);
        $failed = $this->eventsOf(Status::TOOL_FAILED);
        $this->assertSame(Status::TOOL_ERROR_TIME_LIMIT, $failed[0]['error_type']);
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());
    }

    public function testAnAgentThatIsCutShortReturnsItsTextWithANote(): void {
        [$agent, $subHttp] = $this->agent([$this->toolCalls([['s1', 'slow'], ['s2', 'slow']], 'Partial finding.'), $this->text('never')]);
        [$parent, $http] = $this->client([$this->toolCalls([['c1', 'billing']], ''), $this->text('Final answer.')]);

        $response = $parent->chat([new Message('user', 'Hi')], $this->options([$agent], 10.0));

        $this->assertCount(1, $subHttp->getRequests(), 'a nested run makes no final request');
        $toolResult = json_decode($http->getRequests()[1]->getBody(), true)['messages'][2];
        $this->assertSame('Partial finding.'."\n\n".'[The agent "billing" stopped at the time limit of 10 seconds, so its answer may be incomplete.]', $toolResult['content']);
        $this->assertArrayNotHasKey('tools', json_decode($http->getRequests()[1]->getBody(), true), 'the top-level run asks once more without tools');
        $this->assertSame('Final answer.', $response->getMessage()->getContent());
        $this->assertSame(ChatResponse::FINISH_TIME_LIMIT, $response->getFinishReason());

        $runs = $response->getNestedRuns();
        $this->assertCount(1, $runs);
        $this->assertTrue($runs[0]->isTimeLimited());
        $this->assertNull($runs[0]->getError());
        $completed = $this->eventsOf(Status::AGENT_COMPLETED);
        $this->assertTrue($completed[0]['ok']);
        $this->assertTrue($completed[0]['time_limited']);
        $this->assertCount(1, $this->eventsOf(Status::FINAL_SYNTHESIS), 'only the top-level run');
        $this->assertCount(1, $this->eventsOf(Status::TIME_LIMIT_REACHED), 'once for the whole tree');
    }

    public function testACutShortAgentIsNeverAFinalAnswer(): void {
        [$agent] = $this->agent([$this->toolCalls([['s1', 'slow']], 'Partial.'), $this->text('never')], true);
        [$parent, $http] = $this->client([$this->toolCalls([['c1', 'billing']], ''), $this->text('The parent decides.')]);

        $response = $parent->chat([new Message('user', 'Hi')], $this->options([$agent], 10.0));

        $this->assertCount(2, $http->getRequests(), 'the parent still gets its final request');
        $this->assertSame('The parent decides.', $response->getMessage()->getContent());
    }

    public function testAnAgentThatFinishesInTimeIsNotMarked(): void {
        [$agent] = $this->agent([$this->text('All done.')]);
        [$parent, $http] = $this->client([$this->toolCalls([['c1', 'billing']], ''), $this->text('Final.')]);

        $response = $parent->chat([new Message('user', 'Hi')], $this->options([$agent], 10.0));

        $this->assertSame('All done.', json_decode($http->getRequests()[1]->getBody(), true)['messages'][2]['content'], 'no note');
        $this->assertFalse($response->getNestedRuns()[0]->isTimeLimited());
        $this->assertArrayNotHasKey('time_limited', $this->eventsOf(Status::AGENT_COMPLETED)[0]);
        $this->assertSame('stop', $response->getFinishReason());
    }

    public function testAnAgentThatEndsAfterTheDeadlineWithoutBeingCutIsNotMarked(): void {
        $sub = new CapturingMockProvider('sub', 'Finished anyway.');
        $agent = new AgentTool('billing', 'Billing', $sub, 'x');
        $agent->setRunHooks(function (): void {
            $this->now = 100.0;
        }, null);
        [$parent, $http] = $this->client([$this->toolCalls([['c1', 'billing']], ''), $this->text('Final.')]);

        $response = $parent->chat([new Message('user', 'Hi')], $this->options([$agent], 10.0));

        $this->assertSame('Finished anyway.', json_decode($http->getRequests()[1]->getBody(), true)['messages'][2]['content']);
        $this->assertFalse($response->getNestedRuns()[0]->isTimeLimited());
    }

    public function testTheResultOfARunKeepsTheMarkInItsArrayForm(): void {
        $result = new RunResult('a', 'm', null, 1, [], 5, null, null, true);

        $this->assertTrue($result->toArray()['time_limited']);
        $this->assertTrue(RunResult::fromArray($result->toArray())->isTimeLimited());
        $this->assertFalse((new RunResult('a', 'm', null, 1, [], 5))->isTimeLimited());
        $this->assertFalse((new RunResult('a', 'm', null, 1, [], 5))->toArray()['time_limited']);
        $this->assertFalse(RunResult::fromArray(['agent' => 'a'])->isTimeLimited(), 'data written before the field existed');
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function eventsOf(string $status): array {
        return array_values(array_map(fn ($e) => $e[1], array_filter($this->events, fn ($e) => $e[0] === $status)));
    }

    private function slow(): Tool {
        return new Tool('slow', 'slow', ['type' => 'object', 'properties' => new \stdClass()], function (): string {
            $this->now = 11.0;

            return 'slow done';
        });
    }

    /**
     * An agent whose own tool spends the shared budget.
     *
     * @return array{0: AgentTool, 1: FakeHttpClient}
     */
    private function agent(array $responses, bool $finalAnswer = false): array {
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $agent = new AgentTool('billing', 'Billing', $client, 'x', options: [
            ChatOption::TOOLS => [$this->slow()],
            ChatOption::AUTO_EXECUTE_TOOLS => true,
        ], finalAnswer: $finalAnswer);

        return [$agent, $http];
    }

    private function options(array $tools, float $limit): array {
        $this->now = 0.0;

        return [
            ChatOption::TOOLS => $tools,
            ChatOption::AUTO_EXECUTE_TOOLS => true,
            ChatOption::RUN_CONTEXT => RunContext::root(null, new RunStats(null, null, $limit, 0.0, fn (): float => $this->now), new CallbackStatusEmitter(function (string $status, array $context): void {
                $this->events[] = [$status, $context];
            })),
        ];
    }

    private function client(array $responses): array {
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }
        $this->events = [];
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
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]));
    }

    private function toolCalls(array $calls, string $content): HttpResponse {
        $toolCalls = array_map(fn (array $c): array => ['id' => $c[0], 'type' => 'function', 'function' => ['name' => $c[1], 'arguments' => $c[1] === 'billing' ? '{"task":"t"}' : '{}']], $calls);

        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content, 'tool_calls' => $toolCalls], 'finish_reason' => 'tool_calls']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]));
    }
}
