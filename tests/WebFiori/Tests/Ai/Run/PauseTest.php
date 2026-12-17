<?php
namespace WebFiori\Tests\Ai\Run;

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
use WebFiori\Ai\Run\PendingInput;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Ai\Tool\ToolResult;
use WebFiori\Ai\Usage;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * A tool asks the user, and the tool loop pauses (ADR-0066 sections 1 to 3, #222).
 */
class PauseTest extends TestCase {
    public function testAnEmptyQuestionIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);

        ToolResponse::needsInput('  ');
    }

    public function testAnUnknownVersionIsRejected(): void {
        $data = (new PausedRun('r1', 100, 'openai', 'm', [new Message('user', 'x')], [], [new PendingInput('c1', 't', [], 'Q?', [])], 1, null, [], ['agent_calls' => 0, 'calls_by_agent' => [], 'max_depth' => null, 'max_agent_calls' => null]))->toArray();
        $data['version'] = 99;

        try {
            PausedRun::fromArray($data);
            $this->fail('expected ResumeStateException');
        } catch (ResumeStateException $e) {
            $this->assertSame(ResumeStateException::REASON_UNSUPPORTED_VERSION, $e->getReason());
            $this->assertStringContainsString('99', $e->getMessage());
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadablePendingInputs')]
    public function testAnUnreadablePendingInputIsRejected(array $data): void {
        try {
            PendingInput::fromArray($data);
            $this->fail('expected ResumeStateException');
        } catch (ResumeStateException $e) {
            $this->assertSame(ResumeStateException::REASON_INVALID_FORMAT, $e->getReason());
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableStates')]
    public function testAnUnreadableStateIsRejected(array $data): void {
        try {
            PausedRun::fromArray($data);
            $this->fail('expected ResumeStateException');
        } catch (ResumeStateException $e) {
            $this->assertSame(ResumeStateException::REASON_INVALID_FORMAT, $e->getReason());
        }
    }

    public function testAPausedRunNeedsAPendingInput(): void {
        $this->expectException(\InvalidArgumentException::class);

        new PausedRun('r1', 100, 'openai', 'm', [], [], [], 1, null, [], []);
    }

    public function testAPauseWinsOverFinalResultsAndKeepsThemAsResults(): void {
        $final = new Tool('report', 'Report', ['type' => 'object', 'properties' => new \stdClass()], fn (): ToolResponse => ToolResponse::final('the report'));
        [$client] = $this->client([$this->toolCalls([['c1', 'report', '{}'], ['c2', 'choose', '{}']], 1, 1)]);

        $response = $client->chat([new Message('user', 'Hi')], $this->options([$final, $this->asking('choose', 'Q?')]));

        $this->assertTrue($response->isPaused());
        $this->assertSame('the report', $response->getPausedRun()->getCompletedResults()['c1']->getContent());
    }

    public function testAQuestionDoesNotCountAsAFailedToolCall(): void {
        $events = [];
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1)], $events);

        $client->chat([new Message('user', 'Hi')], $this->options([$this->asking('choose', 'Q?')]));

        $this->assertNull($this->first($events, Status::TOOL_FAILED));
        $completed = $this->first($events, Status::TOOL_COMPLETED);
        $this->assertTrue($completed['ok']);
        $this->assertTrue($completed['needs_input']);
    }

    public function testAQuestionInTheIterationThatHitsTheCapStillPauses(): void {
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1)]);

        $response = $client->chat([new Message('user', 'Hi')], $this->options([$this->asking('choose', 'Q?')], [
            ChatOption::MAX_TOOL_ITERATIONS => 1,
            ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true,
        ]));

        $this->assertTrue($response->isPaused());
        $this->assertCount(1, $http->getRequests(), 'no synthesis while waiting for the user');
    }

    public function testChatResponseKeepsThePausedRunWhenSerialized(): void {
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1)]);
        $response = $client->chat([new Message('user', 'Hi')], $this->options([$this->asking('choose', 'Q?')]));

        $restored = ChatResponse::fromArray(json_decode(json_encode($response->toArray()), true));

        $this->assertTrue($restored->isPaused());
        $this->assertEquals($response->getPausedRun()->toArray(), $restored->getPausedRun()->toArray());
        $this->assertNull(ChatResponse::fromArray((new ChatResponse(new Message('assistant', 'x'), 'm'))->toArray())->getPausedRun());
    }

    public function testEveryQuestionOfTheIterationIsAskedTogether(): void {
        [$client] = $this->client([$this->toolCalls([['c1', 'a', '{}'], ['c2', 'b', '{}']], 1, 1)]);

        $paused = $client->chat([new Message('user', 'Hi')], $this->options([$this->asking('a', 'First?'), $this->asking('b', 'Second?')]))->getPausedRun();

        $this->assertSame(['First?', 'Second?'], array_map(fn (PendingInput $p) => $p->getQuestion(), $paused->getPendingInputs()));
        $this->assertSame([], $paused->getCompletedResults());
    }
    // ---- ToolResponse::needsInput() -----------------------------------------------------

    public function testNeedsInputCarriesTheQuestionAndOptions(): void {
        $r = ToolResponse::needsInput('Which team?', ['billing', 'support']);

        $this->assertTrue($r->isInputRequest());
        $this->assertSame('Which team?', $r->getQuestion());
        $this->assertSame(['billing', 'support'], $r->getInputOptions());
        $this->assertSame('Which team?', $r->getText());
        $this->assertFalse($r->isError());
        $this->assertFalse($r->isFinal());
    }

    public function testOptionsAreOptional(): void {
        $this->assertSame([], ToolResponse::needsInput('Your name?')->getInputOptions());
    }

    public function testOptionsMustBeAListOfStrings(): void {
        foreach ([['a' => 'x'], ['x', 2], ['']] as $options) {
            try {
                ToolResponse::needsInput('Q?', $options);
                $this->fail('expected InvalidArgumentException for '.json_encode($options));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('options', $e->getMessage());
            }
        }
    }

    public function testOtherResponsesAreNotInputRequests(): void {
        $this->assertFalse(ToolResponse::text('x')->isInputRequest());
        $this->assertNull(ToolResponse::text('x')->getQuestion());
        $this->assertSame([], ToolResponse::text('x')->getInputOptions());
    }

    public function testPausedRunRoundTripsThroughAnArray(): void {
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{"x":1}'], ['c2', 'lookup', '{}']], 7, 3)]);
        $paused = $client->chat([new Message('system', 'Be brief.'), new Message('user', 'Hi')], $this->options([$this->asking('choose', 'Q?', ['a']), $this->plain('lookup')]))->getPausedRun();

        $data = json_decode(json_encode($paused->toArray()), true);
        $restored = PausedRun::fromArray($data);

        $this->assertSame(1, $data['version']);
        $this->assertArrayNotHasKey('signature', $data);
        $this->assertEquals($paused->toArray(), $restored->toArray());
        $this->assertFalse($restored->isVerified(), 'read without a key');
        $this->assertSame($paused->toArray(), $restored->toArray());
    }

    public function testPausedRunWithoutUsageOrNestedRunsRoundTrips(): void {
        $paused = new PausedRun('r1', 100, 'openai', 'm', [new Message('user', 'x')], [], [new PendingInput('c1', 't', [], 'Q?', [])], 1, null, [], ['agent_calls' => 0, 'calls_by_agent' => [], 'max_depth' => null, 'max_agent_calls' => null]);

        $this->assertEquals($paused->toArray(), PausedRun::fromArray($paused->toArray())->toArray());
        $this->assertNull(PausedRun::fromArray($paused->toArray())->getUsage());
    }

    // ---- PausedRun and PendingInput as data ----------------------------------------------------

    public function testPendingInputRoundTripsThroughAnArray(): void {
        $p = new PendingInput('c1', 'choose', ['topic' => 'refund'], 'Which?', ['a', 'b']);

        $this->assertSame(['tool_call_id' => 'c1', 'tool' => 'choose', 'arguments' => ['topic' => 'refund'], 'question' => 'Which?', 'options' => ['a', 'b']], $p->toArray());
        $this->assertEquals($p, PendingInput::fromArray($p->toArray()));
    }

    // ---- the loop pauses ------------------------------------------------------------------

    public function testTheLoopPausesWhenAToolAsksAndSendsNoFurtherRequest(): void {
        $events = [];
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'choose', '{"topic":"refund"}']], 100, 10)], $events);

        $response = $client->chat([new Message('user', 'Help me')], $this->options([$this->asking('choose', 'Which team?', ['billing', 'support'])]));

        $this->assertCount(1, $http->getRequests(), 'no request after the question');
        $this->assertTrue($response->isPaused());
        $this->assertSame(ChatResponse::FINISH_PAUSED, $response->getFinishReason());
        $this->assertSame('', $response->getMessage()->getContent());
        $this->assertFalse($response->hasToolCalls());
        $this->assertEquals(new Usage(100, 10), $response->getUsage());
        $paused = $response->getPausedRun();
        $this->assertInstanceOf(PausedRun::class, $paused);
        $this->assertCount(1, $paused->getPendingInputs());
        $pending = $paused->getPendingInputs()[0];
        $this->assertSame('c1', $pending->getToolCallId());
        $this->assertSame('choose', $pending->getTool());
        $this->assertSame(['topic' => 'refund'], $pending->getArguments());
        $this->assertSame('Which team?', $pending->getQuestion());
        $this->assertSame(['billing', 'support'], $pending->getOptions());
        $pausedEvent = $this->first($events, Status::PAUSED);
        $this->assertSame([['tool_call_id' => 'c1', 'tool' => 'choose', 'question' => 'Which team?', 'options' => ['billing', 'support']]], $pausedEvent['pending_inputs']);
        $this->assertTrue($this->first($events, Status::COMPLETED)['paused']);
    }

    public function testThePausedStateHoldsTheConversationAndTheRun(): void {
        [$client] = $this->client([
            $this->toolCalls([['c1', 'lookup', '{}']], 10, 1),
            $this->toolCalls([['c2', 'choose', '{}']], 20, 2),
        ]);

        $response = $client->chat([new Message('user', 'Help me')], $this->options([$this->plain('lookup'), $this->asking('choose', 'Q?')], ['model' => 'gpt-4o-mini']));

        $paused = $response->getPausedRun();
        $this->assertSame(2, $paused->getIteration());
        $this->assertSame('openai', $paused->getProvider());
        $this->assertSame('gpt-4o-mini', $paused->getModel());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $paused->getRunId());
        $this->assertEqualsWithDelta(time(), $paused->getCreatedAt(), 5);
        $roles = array_map(fn (Message $m) => $m->getRole(), $paused->getMessages());
        $this->assertSame(['user', 'assistant', 'tool', 'assistant'], $roles, 'up to the assistant turn that asked');
        $this->assertSame('c2', $paused->getMessages()[3]->getToolCalls()[0]->getId());
        $this->assertEquals(new Usage(30, 3), $paused->getUsage());
        $this->assertEquals(new Usage(30, 3), $response->getUsage());
    }

    public function testThePausedStateKeepsNestedRunsAndTheStatsOfTheRun(): void {
        $sub = new CapturingMockProvider('sub', 'agent answer');
        $agent = new AgentTool('billing', 'Billing', $sub, 'x', maxCallsPerRun: 3);
        [$client] = $this->client([$this->toolCalls([['c1', 'billing', '{"task":"t"}'], ['c2', 'choose', '{}']], 1, 1)]);

        $response = $client->chat([new Message('user', 'Hi')], $this->options([$agent, $this->asking('choose', 'Q?')], [ChatOption::MAX_AGENT_CALLS => 4, ChatOption::MAX_AGENT_DEPTH => 2]));

        $paused = $response->getPausedRun();
        $this->assertCount(1, $paused->getNestedRuns());
        $this->assertSame('billing', $paused->getNestedRuns()[0]->getAgent());
        $this->assertSame(['agent_calls' => 1, 'calls_by_agent' => ['billing' => 1], 'max_depth' => 2, 'max_agent_calls' => 4], $paused->getStats());
        $this->assertCount(1, $response->getNestedRuns(), 'the response reports them too');
    }

    public function testToolsThatDoNotAskStillRunAndTheirResultsAreKept(): void {
        $ran = [];
        $lookup = new Tool('lookup', 'Lookup', ['type' => 'object', 'properties' => new \stdClass()], function () use (&$ran): string
        {
            $ran[] = 'lookup';

            return 'found 3';
        });
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{}'], ['c2', 'lookup', '{}']], 1, 1)]);

        $paused = $client->chat([new Message('user', 'Hi')], $this->options([$this->asking('choose', 'Q?'), $lookup]))->getPausedRun();

        $this->assertSame(['lookup'], $ran, 'the other tool of the iteration ran');
        $completed = $paused->getCompletedResults();
        $this->assertSame(['c2'], array_keys($completed));
        $this->assertInstanceOf(ToolResult::class, $completed['c2']);
        $this->assertSame('found 3', $completed['c2']->getContent());
        $this->assertSame('lookup', $completed['c2']->getName());
        $this->assertSame(['c1'], array_map(fn (PendingInput $p) => $p->getToolCallId(), $paused->getPendingInputs()));
    }

    public function testWithoutAQuestionNothingChanges(): void {
        [$client] = $this->client([$this->toolCalls([['c1', 'lookup', '{}']], 1, 1), $this->text('done')]);

        $response = $client->chat([new Message('user', 'Hi')], $this->options([$this->plain('lookup')]));

        $this->assertFalse($response->isPaused());
        $this->assertNull($response->getPausedRun());
        $this->assertSame('stop', $response->getFinishReason());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadablePendingInputs(): array {
        $good = (new PendingInput('c1', 'choose', [], 'Q?', []))->toArray();

        return [
            'no tool call id' => [array_diff_key($good, ['tool_call_id' => 1])],
            'empty tool' => [['tool' => ''] + $good],
            'question not a string' => [['question' => 5] + $good],
            'arguments not an array' => [['arguments' => 'x'] + $good],
            'no options' => [array_diff_key($good, ['options' => 1])],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadableStates(): array {
        $good = (new PausedRun('r1', 100, 'openai', 'm', [new Message('user', 'x')], [], [new PendingInput('c1', 't', [], 'Q?', [])], 1, null, [], ['agent_calls' => 0, 'calls_by_agent' => [], 'max_depth' => null, 'max_agent_calls' => null]))->toArray();
        $without = fn (string $key): array => array_diff_key($good, [$key => true]);

        return [
            'empty' => [[]],
            'no messages' => [$without('messages')],
            'no pending inputs' => [$without('pending_inputs')],
            'empty pending inputs' => [['pending_inputs' => []] + $good],
            'messages not a list' => [['messages' => 'x'] + $good],
            'messages an object, not a list' => [['messages' => ['first' => $good['messages'][0]]] + $good],
            'bad run id' => [['run_id' => 5] + $good],
            'bad created_at' => [['created_at' => 'now'] + $good],
            'bad iteration' => [['iteration' => -1] + $good],
            'pending input not an array' => [['pending_inputs' => ['x']] + $good],
            'completed results not an array' => [['completed_results' => 'x'] + $good],
        ];
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function asking(string $name, string $question, array $options = []): Tool {
        return new Tool($name, $name, ['type' => 'object', 'properties' => new \stdClass()], fn (): ToolResponse => ToolResponse::needsInput($question, $options));
    }

    private function client(array $responses, ?array &$events = null): array {
        $events = [];
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context) use (&$events): void
        {
            $events[] = [$status, $context];
        }));

        return [$client, $http];
    }

    private function first(array $events, string $status): ?array {
        foreach ($events as [$s, $context]) {
            if ($s === $status) {
                return $context;
            }
        }

        return null;
    }

    private function options(array $tools, array $extra = []): array {
        return array_merge([ChatOption::TOOLS => $tools, ChatOption::AUTO_EXECUTE_TOOLS => true], $extra);
    }

    private function plain(string $name): Tool {
        return new Tool($name, $name, ['type' => 'object', 'properties' => new \stdClass()], fn (): string => 'ok');
    }

    private function text(string $text): HttpResponse {
        return new HttpResponse(200, [], json_encode(['model' => 'gpt-4o', 'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']]]));
    }

    private function toolCalls(array $calls, int $prompt, int $completion): HttpResponse {
        $toolCalls = [];

        foreach ($calls as [$id, $name, $arguments]) {
            $toolCalls[] = ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $arguments]];
        }

        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls], 'finish_reason' => 'tool_calls']],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion],
        ]));
    }
}
