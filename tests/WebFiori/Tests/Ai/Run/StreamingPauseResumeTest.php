<?php

namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Context\ContextWindowStrategyInterface;
use WebFiori\Ai\Exception\InvalidConfigException;
use WebFiori\Ai\Exception\ResumeStateException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\Anthropic\AnthropicClient;
use WebFiori\Ai\Provider\Anthropic\AnthropicClientConfig;
use WebFiori\Ai\Run\PausedRun;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\InputAwareToolInterface;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Ai\Usage;

/**
 * Pausing and resuming the streaming tool loop (ADR-0066 section 7, #222).
 */
class StreamingPauseResumeTest extends TestCase {
    private array $events = [];

    public function testAStreamPausesAndHandsThePausedResponseToOnComplete(): void {
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'lookup', '{}'], ['t2', 'choose', '{}']], 'Let me ask.')]);

        [$tokens, $response] = $this->stream($client, [new Message('user', 'Hi')], $this->options());

        $this->assertSame('', $tokens, 'no tokens of the paused turn');
        $this->assertTrue($response->isPaused());
        $this->assertSame(ChatResponse::FINISH_PAUSED, $response->getFinishReason());
        $this->assertEquals(new Usage(20, 10), $response->getUsage());
        $this->assertEquals(new Usage(20, 10), $response->getPausedRun()->getUsage());
        $this->assertSame(['t1'], array_keys($response->getPausedRun()->getCompletedResults()));
        $this->assertSame('t2', $response->getPausedRun()->getPendingInputs()[0]->getToolCallId());
        $this->assertSame(1, $response->getPausedRun()->getIteration());
        $this->assertCount(1, $http->getRequests());
        $this->assertCount(1, array_filter($this->events, fn ($e) => $e[0] === Status::PAUSED));
    }

    public function testThePausedUsageCoversEveryTurnOnce(): void {
        [$client] = $this->client([$this->toolUseTurn([['t1', 'lookup', '{}']]), $this->toolUseTurn([['t2', 'choose', '{}']])]);

        [, $response] = $this->stream($client, [new Message('user', 'Hi')], $this->options());

        $this->assertEquals(new Usage(40, 20), $response->getUsage());
        $this->assertSame(2, $response->getPausedRun()->getIteration());
    }

    public function testAResumeThroughStreamChatStreamsTheRest(): void {
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'choose', '{}']]), $this->textTurn('Routed to billing.')]);
        [, $paused] = $this->stream($client, [new Message('user', 'Hi')], $this->options());
        $this->events = [];

        [$tokens, $response] = $this->stream($client, [], $this->options([ChatOption::RESUME => $paused->getPausedRun()->toArray(), ChatOption::RESUME_ANSWER => 'billing']));

        $this->assertSame('Routed to billing.', $tokens);
        $this->assertFalse($response->isPaused());
        $this->assertEquals(new Usage(50, 15), $response->getUsage());
        $this->assertStringContainsString('The user answered: billing', $http->getRequests()[1]->getBody());
        $resumed = array_values(array_filter($this->events, fn ($e) => $e[0] === Status::RESUMED));
        $this->assertSame(['t1'], $resumed[0][1]['answered']);
    }

    public function testAStatePausedByChatCanBeResumedByStreamChat(): void {
        [$client, $http] = $this->client([]);
        $http->addResponse(new \WebFiori\Ai\Http\HttpResponse(200, [], json_encode([
            'id' => 'msg_1', 'model' => 'claude-sonnet-4-20250514', 'stop_reason' => 'tool_use',
            'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'choose', 'input' => new \stdClass()]],
            'usage' => ['input_tokens' => 5, 'output_tokens' => 5],
        ])));
        $http->addStreamingChunks($this->textTurn('done'));
        $paused = $client->chat([new Message('user', 'Hi')], $this->options())->getPausedRun();

        [$tokens] = $this->stream($client, [], $this->options([ChatOption::RESUME => $paused, ChatOption::RESUME_ANSWER => 'x']));

        $this->assertSame('done', $tokens);
    }

    public function testAToolThatAsksAgainPausesTheStreamAgainWithoutARequest(): void {
        $tool = $this->confirming(fn (string $answer): string|ToolResponse => ToolResponse::needsInput('Yes or no?'));
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'delete', '{}']])]);
        [, $paused] = $this->stream($client, [new Message('user', 'Hi')], $this->options([], [$tool]));

        [$tokens, $again] = $this->stream($client, [], $this->options([ChatOption::RESUME => $paused->getPausedRun(), ChatOption::RESUME_ANSWER => 'maybe'], [$tool]));

        $this->assertSame('', $tokens);
        $this->assertTrue($again->isPaused());
        $this->assertSame('Yes or no?', $again->getPausedRun()->getPendingInputs()[0]->getQuestion());
        $this->assertEquals(new Usage(20, 10), $again->getUsage(), 'the usage of the first turn, counted once');
        $this->assertSame(1, $again->getPausedRun()->getIteration());
        $this->assertCount(1, $http->getRequests());
    }

    public function testAnAnswerThatEndsTheRunIsStreamedAsOneChunk(): void {
        $tool = $this->confirming(fn (string $answer): string|ToolResponse => ToolResponse::final("Deleted ($answer)."));
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'delete', '{}']])]);
        [, $paused] = $this->stream($client, [new Message('user', 'Hi')], $this->options([], [$tool]));

        [$tokens, $response] = $this->stream($client, [], $this->options([ChatOption::RESUME => $paused->getPausedRun(), ChatOption::RESUME_ANSWER => 'yes'], [$tool]));

        $this->assertSame('Deleted (yes).', $tokens);
        $this->assertSame('Deleted (yes).', $response->getMessage()->getContent());
        $this->assertCount(1, $http->getRequests());
    }

    public function testTheIterationCountContinuesAcrossAStreamingPause(): void {
        [$client, $http] = $this->client([
            $this->toolUseTurn([['t1', 'lookup', '{}']]),
            $this->toolUseTurn([['t2', 'choose', '{}']]),
            $this->toolUseTurn([['t3', 'lookup', '{}']]),
            $this->textTurn('synthesized'),
        ]);
        $options = $this->options([ChatOption::MAX_TOOL_ITERATIONS => 2, ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true]);
        [, $paused] = $this->stream($client, [new Message('user', 'Hi')], $options);

        [$tokens] = $this->stream($client, [], $options + [ChatOption::RESUME => $paused->getPausedRun(), ChatOption::RESUME_ANSWER => 'x']);

        $this->assertSame('synthesized', $tokens);
        $this->assertCount(4, $http->getRequests());
    }

    public function testTheContextStrategySeesTheAnswersOnce(): void {
        [$client] = $this->client([$this->toolUseTurn([['t1', 'choose', '{}']]), $this->textTurn('ok')]);
        [, $paused] = $this->stream($client, [new Message('user', 'Hi')], $this->options());
        $strategy = new class implements ContextWindowStrategyInterface {
            public array $seen = [];

            public function getReservedTokens(): int {
                return 0;
            }

            public function truncate(array $messages, int $maxTokens, array $tools = []): array {
                $this->seen[] = array_map(fn (Message $m) => $m->getRole(), $messages);

                return $messages;
            }
        };
        $client->setContextWindowStrategy($strategy);
        $this->events = [];

        $this->stream($client, [], $this->options([ChatOption::RESUME => $paused->getPausedRun(), ChatOption::RESUME_ANSWER => 'x']));

        $this->assertSame([['user', 'assistant', 'tool']], $strategy->seen);
        $this->assertCount(1, array_filter($this->events, fn ($e) => $e[0] === Status::TRUNCATING_CONTEXT));
    }

    public function testTheChecksOfAResumeRunBeforeTheStreamStarts(): void {
        [$client, $http] = $this->client([$this->toolUseTurn([['t1', 'choose', '{}']])]);
        [, $paused] = $this->stream($client, [new Message('user', 'Hi')], $this->options());
        $state = $paused->getPausedRun();

        foreach ([
            [[new Message('user', 'x')], [ChatOption::RESUME => $state, ChatOption::RESUME_ANSWER => 'x'], InvalidConfigException::class],
            [[], [ChatOption::RESUME => $state, ChatOption::RESUME_ANSWER => ['t9' => 'x']], ResumeStateException::class],
            [[], [ChatOption::RESUME => $state, ChatOption::RESUME_ANSWER => 'x', ChatOption::RUN_CONTEXT => RunContext::root()], InvalidConfigException::class],
        ] as [$messages, $resume, $exception]) {
            try {
                $this->stream($client, $messages, $this->options($resume));
                $this->fail("expected $exception");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($exception, $e);
            }
        }

        $this->assertCount(1, $http->getRequests());
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function confirming(callable $onAnswer): InputAwareToolInterface {
        return new class ($onAnswer) implements InputAwareToolInterface {
            public function __construct(private $onAnswer) {
            }

            public function execute(array $arguments): string|ToolResponse {
                return ToolResponse::needsInput('Delete?', ['yes', 'no']);
            }

            public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
                return ($this->onAnswer)($answer);
            }

            public function getDescription(): string {
                return 'Deletes';
            }

            public function getName(): string {
                return 'delete';
            }

            public function getParameters(): array {
                return ['type' => 'object', 'properties' => new \stdClass()];
            }
        };
    }

    /**
     * @return array{0: string, 1: ChatResponse|null}
     */
    private function stream(AnthropicClient $client, array $messages, array $options): array {
        $tokens = '';
        $response = null;
        $client->streamChat($messages, function (string $t) use (&$tokens): void {
            $tokens .= $t;
        }, function ($r) use (&$response): void {
            $response = $r;
        }, null, $options);

        return [$tokens, $response];
    }

    private function client(array $turns): array {
        $http = new FakeHttpClient();

        foreach ($turns as $turn) {
            $http->addStreamingChunks($turn);
        }
        $client = new AnthropicClient(new AnthropicClientConfig(apiKey: 'k', model: 'claude-sonnet-4-20250514'));
        $client->setHttpClient($http);
        $this->events = [];
        $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context): void {
            $this->events[] = [$status, $context];
        }));

        return [$client, $http];
    }

    private function options(array $extra = [], ?array $tools = null): array {
        $tools ??= [
            new Tool('lookup', 'lookup', ['type' => 'object', 'properties' => new \stdClass()], fn (): string => 'found'),
            new Tool('choose', 'choose', ['type' => 'object', 'properties' => new \stdClass()], fn (): ToolResponse => ToolResponse::needsInput('Which team?', ['billing', 'tech'])),
        ];

        return $extra + [ChatOption::TOOLS => $tools, ChatOption::AUTO_EXECUTE_TOOLS => true];
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: string}> $calls Tool call id, name, JSON arguments.
     *
     * @return string[]
     */
    private function toolUseTurn(array $calls, string $precursorText = ''): array {
        $chunks = ['data: '.json_encode(['type' => 'message_start', 'message' => ['id' => 'msg_1', 'model' => 'claude-sonnet-4-20250514', 'usage' => ['input_tokens' => 20]]])."\n\n"];
        $index = 0;

        if ($precursorText !== '') {
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']])."\n\n";
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $precursorText]])."\n\n";
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_stop', 'index' => 0])."\n\n";
            $index = 1;
        }

        foreach ($calls as [$id, $name, $arguments]) {
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_start', 'index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => $id, 'name' => $name]])."\n\n";
            $chunks[] = 'data: '.json_encode(['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => $arguments]])."\n\n";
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
