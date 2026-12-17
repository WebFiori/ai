<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\ContentPart;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolInterface;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Ai\Usage;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * A tool can end the tool loop with its result as the final answer (issue #221).
 */
class FinalToolResultTest extends TestCase {
    public function testAFinalResponseThatFailedIsNotFinal(): void {
        $broken = new Tool('answer', 'Throws', ['type' => 'object', 'properties' => []], function (): ToolResponse
        {
            throw new \RuntimeException('no');
        });
        $http = $this->http([$this->toolCall([['c1', 'answer']], 1, 1), $this->text('recovered', 1, 1)]);

        $response = $this->client($http)->chat([new Message('user', 'go')], $this->options([$broken]));

        $this->assertSame('recovered', $response->getMessage()->getContent());
    }

    // ---- the non-streaming loop ---------------------------------------------------------

    public function testAFinalResultEndsTheLoopWithoutAnotherRequest(): void {
        $events = [];
        $http = $this->http([$this->toolCall([['c1', 'answer']], 100, 10)]);

        $response = $this->client($http, $events)->chat([new Message('user', 'go')], $this->options([$this->finalTool('answer', 'The full answer.')]));

        $this->assertCount(1, $http->getRequests(), 'no request after the final result');
        $this->assertSame('The full answer.', $response->getMessage()->getContent());
        $this->assertSame('assistant', $response->getMessage()->getRole());
        $this->assertFalse($response->hasToolCalls());
        $this->assertSame(ChatResponse::FINISH_TOOL_FINAL, $response->getFinishReason());
        $this->assertSame('gpt-4o', $response->getModel());
        $this->assertEquals(new Usage(100, 10), $response->getUsage(), 'the usage of the request that asked for the tool');
        $completed = $this->first($events, Status::COMPLETED);
        $this->assertSame('answer', $completed['ended_by_tool']);
    }

    public function testAgentFinalAnswerIsOffByDefault(): void {
        $agent = new AgentTool('a', 'A', new CapturingMockProvider('sub', 'text'), 'x');

        $this->assertFalse($agent->isFinalAnswer());
        $this->assertSame('text', $agent->execute(['task' => 't']));
    }

    public function testAgentWithFinalAnswerReturnsAFinalResponse(): void {
        $agent = new AgentTool('a', 'A', new CapturingMockProvider('sub', 'text'), 'x', finalAnswer: true);

        $result = $agent->execute(['task' => 't']);

        $this->assertTrue($agent->isFinalAnswer());
        $this->assertInstanceOf(ToolResponse::class, $result);
        $this->assertTrue($result->isFinal());
        $this->assertSame('text', $result->getText());
    }

    // ---- AgentTool ----------------------------------------------------------------------

    public function testAnAgentWithFinalAnswerEndsTheParentRunWithItsAnswer(): void {
        $sub = new CapturingMockProvider('sub', 'The specialist answer.');
        $agent = new AgentTool('specialist', 'Specialist', $sub, 'x', finalAnswer: true);
        $http = $this->http([$this->toolCall([['c1', 'specialist']], 100, 10)]);

        $response = $this->client($http)->chat([new Message('user', 'go')], $this->options([$agent]));

        $this->assertCount(1, $http->getRequests(), 'decide and run the specialist: two requests become one on the parent');
        $this->assertSame('The specialist answer.', $response->getMessage()->getContent());
        $this->assertSame(ChatResponse::FINISH_TOOL_FINAL, $response->getFinishReason());
        $this->assertCount(1, $response->getNestedRuns());
    }

    public function testAnErrorCanNeverBeFinal(): void {
        $this->assertFalse((new ToolResponse('a', [], true, true))->isFinal());
    }

    public function testAnUnknownToolDoesNotEndTheLoop(): void {
        $http = $this->http([$this->toolCall([['c1', 'missing']], 1, 1), $this->text('recovered', 1, 1)]);

        $response = $this->client($http)->chat([new Message('user', 'go')], $this->options([$this->finalTool('answer', 'x')]));

        $this->assertSame('recovered', $response->getMessage()->getContent());
    }

    public function testARefusedAgentWithFinalAnswerIsNotFinal(): void {
        $agent = new AgentTool('a', 'A', new CapturingMockProvider('sub', 'text'), 'x', maxCallsPerRun: 0, finalAnswer: true);

        $result = $agent->execute(['task' => 't']);

        $this->assertTrue($result->isError());
        $this->assertFalse($result->isFinal());
    }
    // ---- ToolResponse -----------------------------------------------------------------

    public function testFinalResponseIsFinalAndNotAnError(): void {
        $response = ToolResponse::final('the answer');

        $this->assertTrue($response->isFinal());
        $this->assertFalse($response->isError());
        $this->assertSame('the answer', $response->getText());
    }

    public function testFinalResponseKeepsItsParts(): void {
        $part = ContentPart::text('extra');

        $this->assertSame([$part], ToolResponse::final('a', [$part])->getParts());
    }

    public function testMixedResultsContinueTheLoop(): void {
        $events = [];
        $http = $this->http([
            $this->toolCall([['c1', 'answer'], ['c2', 'plain']], 1, 1),
            $this->text('the model answered', 1, 1),
        ]);

        $response = $this->client($http, $events)->chat([new Message('user', 'go')], $this->options([
            $this->finalTool('answer', 'final text'),
            $this->plainTool('plain'),
        ]));

        $this->assertCount(2, $http->getRequests());
        $this->assertSame('the model answered', $response->getMessage()->getContent());
        $this->assertSame('stop', $response->getFinishReason());
        $this->assertArrayNotHasKey('ended_by_tool', $this->first($events, Status::COMPLETED));
        $sentBack = json_decode($http->getRequests()[1]->getBody(), true)['messages'];
        $this->assertSame('final text', $sentBack[2]['content'], 'a final text in a mixed iteration goes to the model like any result');
    }

    public function testNoFinalSynthesisRunsAfterAFinalResult(): void {
        $http = $this->http([$this->toolCall([['c1', 'answer']], 1, 1)]);

        $response = $this->client($http)->chat([new Message('user', 'go')], $this->options([$this->finalTool('answer', 'done')], [
            ChatOption::MAX_TOOL_ITERATIONS => 1,
            ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true,
        ]));

        $this->assertCount(1, $http->getRequests());
        $this->assertSame('done', $response->getMessage()->getContent());
    }

    public function testOtherResponsesAreNotFinal(): void {
        $this->assertFalse(ToolResponse::text('a')->isFinal());
        $this->assertFalse(ToolResponse::error('a')->isFinal());
        $this->assertFalse((new ToolResponse('a'))->isFinal());
    }

    public function testSeveralFinalResultsAreJoined(): void {
        $events = [];
        $http = $this->http([$this->toolCall([['c1', 'first'], ['c2', 'second']], 1, 1)]);

        $response = $this->client($http, $events)->chat([new Message('user', 'go')], $this->options([
            $this->finalTool('first', 'Part one.'),
            $this->finalTool('second', 'Part two.'),
        ]));

        $this->assertSame("Part one.\n\nPart two.", $response->getMessage()->getContent());
        $this->assertSame('first,second', $this->first($events, Status::COMPLETED)['ended_by_tool']);
    }

    public function testStreamingContinuesWhenResultsAreMixed(): void {
        $http = new FakeHttpClient();
        $http->addStreamingChunks($this->streamedToolCall('c1', 'plain', 1, 1));
        $http->addStreamingChunks($this->streamedText('model text', 1, 1));
        $completed = null;

        $this->client($http)->streamChat(
            [new Message('user', 'go')],
            function (): void
            {
            },
            function ($response) use (&$completed): void
            {
                $completed = $response;
            },
            null,
            $this->options([$this->plainTool('plain')])
        );

        $this->assertCount(2, $http->getRequests());
        $this->assertSame('model text', $completed->getMessage()->getContent());
    }

    // ---- streaming ----------------------------------------------------------------------

    public function testStreamingStreamsTheFinalResultAsOneChunk(): void {
        $http = new FakeHttpClient();
        $http->addStreamingChunks($this->streamedToolCall('c1', 'answer', 100, 10));
        $tokens = [];
        $completed = null;

        $this->client($http)->streamChat(
            [new Message('user', 'go')],
            function (string $token) use (&$tokens): void
            {
                $tokens[] = $token;
            },
            function ($response) use (&$completed): void
            {
                $completed = $response;
            },
            null,
            $this->options([$this->finalTool('answer', 'Streamed final.')])
        );

        $this->assertCount(1, $http->getRequests());
        $this->assertSame(['Streamed final.'], $tokens);
        $this->assertSame('Streamed final.', $completed->getMessage()->getContent());
        $this->assertSame(ChatResponse::FINISH_TOOL_FINAL, $completed->getFinishReason());
        $this->assertEquals(new Usage(100, 10), $completed->getUsage());
    }

    public function testUsageCoversEveryRequestBeforeTheFinalResult(): void {
        $http = $this->http([
            $this->toolCall([['c1', 'plain']], 100, 10),
            $this->toolCall([['c2', 'answer']], 200, 20),
        ]);

        $response = $this->client($http)->chat([new Message('user', 'go')], $this->options([$this->plainTool('plain'), $this->finalTool('answer', 'done')]));

        $this->assertCount(2, $http->getRequests());
        $this->assertEquals(new Usage(300, 30), $response->getUsage());
        $this->assertSame('done', $response->getMessage()->getContent());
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

    private function finalTool(string $name, string $text): ToolInterface {
        return new Tool($name, $name, ['type' => 'object', 'properties' => []], fn (): ToolResponse => ToolResponse::final($text));
    }

    // ---- helpers -------------------------------------------------------------------------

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

    private function plainTool(string $name): ToolInterface {
        return new Tool($name, $name, ['type' => 'object', 'properties' => []], fn (): string => 'plain result');
    }

    private function streamedText(string $text, int $prompt, int $completion): array {
        return [
            'data: '.json_encode(['model' => 'gpt-4o', 'choices' => [['delta' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => null]]])."\n\n",
            'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]])."\n\n",
            'data: '.json_encode(['choices' => [], 'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion]])."\n\n",
            'data: [DONE]'."\n\n",
        ];
    }

    private function streamedToolCall(string $id, string $name, int $prompt, int $completion): array {
        return [
            'data: '.json_encode(['model' => 'gpt-4o', 'choices' => [['delta' => ['role' => 'assistant', 'tool_calls' => [['index' => 0, 'id' => $id, 'function' => ['name' => $name, 'arguments' => '{}']]]], 'finish_reason' => null]]])."\n\n",
            'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]])."\n\n",
            'data: '.json_encode(['choices' => [], 'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion]])."\n\n",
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

    private function toolCall(array $calls, int $prompt, int $completion): HttpResponse {
        $toolCalls = [];

        foreach ($calls as [$id, $name]) {
            $toolCalls[] = ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{"task":"t"}']];
        }

        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls], 'finish_reason' => 'tool_calls']],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $prompt + $completion],
        ]));
    }
}
