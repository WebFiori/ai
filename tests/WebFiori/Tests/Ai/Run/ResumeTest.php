<?php

namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\ContentPart;
use WebFiori\Ai\Context\ContextWindowStrategyInterface;
use WebFiori\Ai\Context\SlidingWindowStrategy;
use WebFiori\Ai\Exception\InvalidConfigException;
use WebFiori\Ai\Exception\ResumeStateException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Rag\RagProviderInterface;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\PausedRun;
use WebFiori\Ai\Run\PendingInput;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Run\RunStats;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\AgentMemory;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\DomainBoundaries;
use WebFiori\Ai\Tool\InputAwareToolInterface;
use WebFiori\Ai\Tool\LazyTool;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolInterface;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Ai\Usage;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * Resuming a paused tool loop with the user's answers (ADR-0066 sections 4 and 5, #222).
 */
class ResumeTest extends TestCase {
    // ---- the answer reaches the model --------------------------------------------------------

    public function testAnAnswerBecomesTheResultOfAToolThatCannotTakeIt(): void {
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 10, 1), $this->text('Routed to billing.', 20, 2)]);
        $tools = [$this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Help')], $this->options($tools))->getPausedRun();

        $response = $client->resume($paused, 'billing', $this->options($tools));

        $this->assertFalse($response->isPaused());
        $this->assertSame('Routed to billing.', $response->getMessage()->getContent());
        $this->assertCount(2, $http->getRequests());
        $messages = $this->body($http, 1)['messages'];
        $this->assertSame('assistant', $messages[1]['role']);
        $this->assertSame('c1', $messages[1]['tool_calls'][0]['id']);
        $this->assertEquals(['role' => 'tool', 'tool_call_id' => 'c1', 'content' => 'The user answered: billing'], $messages[2]);
        $this->assertSame('The user answered: billing', PendingInput::defaultResult('billing'));
    }

    public function testResultsOfToolsThatDidNotAskAreSentInCallOrder(): void {
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'lookup', '{}'], ['c2', 'choose', '{}'], ['c3', 'lookup', '{}']], 1, 1), $this->text('ok', 1, 1)]);
        $tools = [$this->plain('lookup', 'found'), $this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Help')], $this->options($tools))->getPausedRun();

        $client->resume($paused, 'yes', $this->options($tools));

        $results = array_slice($this->body($http, 1)['messages'], 2);
        $this->assertSame(['c1', 'c2', 'c3'], array_column($results, 'tool_call_id'));
        $this->assertSame(['found', 'The user answered: yes', 'found'], array_column($results, 'content'));
    }

    public function testAnInputAwareToolHandlesItsAnswerWithTheOriginalArguments(): void {
        $tool = $this->inputAware('delete', function (array $arguments, string $answer, RunContext $run): string {
            return $answer === 'yes' ? 'Deleted '.$arguments['filter'].' in '.$run->getToolCallId() : 'Cancelled';
        });
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'delete', '{"filter":"old"}']], 1, 1), $this->text('done', 1, 1)]);
        $paused = $client->chat([new Message('user', 'Clean up')], $this->options([$tool]))->getPausedRun();

        $client->resume($paused, 'yes', $this->options([$tool]));

        $this->assertSame(['execute', 'answer'], $tool->calls, 'acted only on resume');
        $this->assertSame('Deleted old in c1', $this->body($http, 1)['messages'][2]['content']);
    }

    public function testAToolCanAskAgainAndTheRunPausesAgain(): void {
        $tool = $this->inputAware('delete', fn (array $a, string $answer): string|ToolResponse => $answer === 'yes' ? 'Deleted' : ToolResponse::needsInput('Please answer yes or no.', ['yes', 'no']));
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'delete', '{}']], 1, 1), $this->text('done', 1, 1)]);
        $first = $client->chat([new Message('user', 'Clean up')], $this->options([$tool]))->getPausedRun();

        $again = $client->resume($first, 'maybe', $this->options([$tool]));

        $this->assertTrue($again->isPaused());
        $this->assertCount(1, $http->getRequests(), 'nothing sent while still waiting');
        $this->assertSame('Please answer yes or no.', $again->getPausedRun()->getPendingInputs()[0]->getQuestion());
        $this->assertSame(1, $again->getPausedRun()->getIteration());

        $final = $client->resume($again->getPausedRun(), 'yes', $this->options([$tool]));
        $this->assertSame('done', $final->getMessage()->getContent());
        $this->assertSame('Deleted', $this->body($http, 1)['messages'][2]['content']);
    }

    public function testSeveralQuestionsAreAnsweredTogetherByToolCallId(): void {
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'a', '{}'], ['c2', 'b', '{}']], 1, 1), $this->text('ok', 1, 1)]);
        $tools = [$this->asking('a'), $this->asking('b')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();

        $client->chat([], $this->options($tools, [ChatOption::RESUME => $paused, ChatOption::RESUME_ANSWER => ['c2' => 'two', 'c1' => 'one']]));

        $this->assertSame(['The user answered: one', 'The user answered: two'], array_column(array_slice($this->body($http, 1)['messages'], 2), 'content'));
    }

    // ---- the run continues where it stopped ------------------------------------------------

    public function testUsageAndNestedRunsCoverTheWholeRunAcrossThePause(): void {
        $agent = new AgentTool('billing', 'Billing', new CapturingMockProvider('sub', 'agent says hi'), 'x');
        [$client] = $this->client([$this->toolCalls([['c1', 'billing', '{"task":"t"}'], ['c2', 'choose', '{}']], 100, 10), $this->text('ok', 200, 20)]);
        $tools = [$agent, $this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();

        $response = $client->resume(PausedRun::fromArray(json_decode(json_encode($paused->toArray()), true)), 'x', $this->options($tools));

        $this->assertEquals(new Usage(300, 30), $response->getUsage());
        $this->assertSame(['billing'], array_map(fn (RunResult $r) => $r->getAgent(), $response->getNestedRuns()));
    }

    public function testAPauseCannotResetTheAgentCallLimit(): void {
        $sub = new CapturingMockProvider('sub', 'agent');
        $agent = new AgentTool('billing', 'Billing', $sub, 'x');
        [$client, $http] = $this->client([
            $this->toolCalls([['c1', 'billing', '{"task":"t"}'], ['c2', 'choose', '{}']], 1, 1),
            $this->toolCalls([['c3', 'billing', '{"task":"t"}']], 1, 1),
            $this->text('ok', 1, 1),
        ]);
        $tools = [$agent, $this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools, [ChatOption::MAX_AGENT_CALLS => 1]))->getPausedRun();

        $client->resume($paused, 'x', $this->options($tools));

        $this->assertSame(1, $sub->callCount, 'the limit of the paused run still applies, and the resuming call cannot change it');
        $this->assertStringContainsString('was not run', $this->body($http, 2)['messages'][5]['content']);
    }

    public function testTheIterationCountContinuesAcrossThePause(): void {
        [$client, $http] = $this->client([
            $this->toolCalls([['c1', 'lookup', '{}']], 1, 1),
            $this->toolCalls([['c2', 'choose', '{}']], 1, 1),
            $this->toolCalls([['c3', 'lookup', '{}']], 1, 1),
            $this->text('synthesized', 1, 1),
        ]);
        $tools = [$this->plain('lookup', 'ok'), $this->asking('choose')];
        $options = $this->options($tools, [ChatOption::MAX_TOOL_ITERATIONS => 2, ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS => true]);
        $paused = $client->chat([new Message('user', 'Hi')], $options)->getPausedRun();
        $this->assertSame(2, $paused->getIteration());

        $response = $client->resume($paused, 'x', $options);

        $this->assertSame('synthesized', $response->getMessage()->getContent());
        $this->assertCount(4, $http->getRequests(), 'the cap of 2 was reached after the resume, so the synthesis ran');
        $this->assertArrayNotHasKey('tools', $this->body($http, 3));
    }

    public function testStatusEventsAndAModelChangeWarning(): void {
        $events = [];
        $logs = [];
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1), $this->text('ok', 1, 1)], $events);
        $client->setLogCallback(function (string $level, string $message, array $context) use (&$logs): void {
            $logs[] = [$level, $message, $context];
        });
        $tools = [$this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();
        $events = [];

        $client->resume($paused, 'x', $this->options($tools, ['model' => 'gpt-5']));

        $resumed = array_values(array_filter($events, fn ($e) => $e[0] === Status::RESUMED));
        $this->assertCount(1, $resumed);
        $this->assertSame($paused->getRunId(), $resumed[0][1]['paused_run_id']);
        $this->assertSame(['c1'], $resumed[0][1]['answered']);
        $warning = array_values(array_filter($logs, fn ($l) => $l[0] === 'warning' && $l[1] === 'Resuming a paused run with another model'));
        $this->assertSame(['provider' => 'openai', 'paused_model' => 'gpt-4o', 'model' => 'gpt-5'], $warning[0][2]);
    }

    public function testNoWarningWhenTheModelIsTheSame(): void {
        $logs = [];
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1), $this->text('ok', 1, 1)]);
        $client->setLogCallback(function (string $level, string $message) use (&$logs): void {
            $logs[] = $message;
        });
        $tools = [$this->asking('choose')];

        $client->resume($client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun(), 'x', $this->options($tools));

        $this->assertNotContains('Resuming a paused run with another model', $logs);
    }

    public function testTheContextStrategySeesTheAnsweredConversation(): void {
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1), $this->text('ok', 1, 1)]);
        $tools = [$this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();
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

        $client->resume($paused, 'x', $this->options($tools));

        $this->assertSame([['user', 'assistant', 'tool']], $strategy->seen, 'applied once, after the answer was added');
    }

    public function testMemoriesAreNotRecalledAgainOnResume(): void {
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1), $this->text('ok', 1, 1)]);
        $rag = new class implements RagProviderInterface {
            public array $queries = [];

            public function delete(string $id): void {
            }

            public function ingest(string $content, array $metadata = []): string {
                return 'id';
            }

            public function retrieve(string $query, int $topK = 5, array $options = []): array {
                $this->queries[] = $query;

                return [];
            }
        };
        $client->setMemory(new AgentMemory($rag));
        $tools = [$this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();

        $client->resume($paused, 'x', $this->options($tools));

        $this->assertSame(['Hi'], $rag->queries, 'recalled when the run started, not when it resumed');
    }

    public function testDomainBoundariesAreNotCheckedAgainOnResume(): void {
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1), $this->text('continued', 1, 1)]);
        $tools = [$this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();
        $boundaries = new DomainBoundaries(blockPatterns: ['Hi'], redirectTemplate: 'Off topic.');

        $response = $client->resume($paused, 'x', $this->options($tools, [ChatOption::DOMAIN_BOUNDARIES => $boundaries]));

        $this->assertSame('continued', $response->getMessage()->getContent());
        $this->assertCount(2, $http->getRequests());
    }

    public function testTheAnswersAreSentEvenWhenTheResumingCallHasALowerIterationCap(): void {
        [$client, $http] = $this->client([
            $this->toolCalls([['c1', 'lookup', '{}']], 1, 1),
            $this->toolCalls([['c2', 'choose', '{}']], 1, 1),
            $this->text('answered', 1, 1),
        ]);
        $tools = [$this->plain('lookup', 'ok'), $this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();
        $this->assertSame(2, $paused->getIteration());

        $response = $client->resume($paused, 'x', $this->options($tools, [ChatOption::MAX_TOOL_ITERATIONS => 1]));

        $this->assertSame('answered', $response->getMessage()->getContent());
        $this->assertSame('The user answered: x', $this->body($http, 2)['messages'][4]['content']);
    }

    public function testTheContextIsTruncatedOnceOnResume(): void {
        $events = [];
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1), $this->text('ok', 1, 1), $this->text('ok', 1, 1)], $events);
        $tools = [$this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();
        $events = [];
        $without = $client->resume($paused, 'x', $this->options($tools));
        $this->assertSame([], array_values(array_filter($events, fn ($e) => $e[0] === Status::TRUNCATING_CONTEXT)), 'no strategy, no event');
        $client->setContextWindowStrategy(new SlidingWindowStrategy(100000, 0));
        $events = [];

        $client->resume($paused, 'x', $this->options($tools));

        $truncating = array_values(array_filter($events, fn ($e) => $e[0] === Status::TRUNCATING_CONTEXT));
        $this->assertCount(1, $truncating);
        $this->assertSame(1, $truncating[0][1]['iteration']);
        $this->assertSame('ok', $without->getMessage()->getContent());
    }

    public function testTheArgumentsOfResumeWinOverTheOptions(): void {
        [$client, $http, $paused, $tools] = $this->pausedOn(['c1' => 'choose']);

        $client->resume($paused, 'from the argument', $this->options($tools, [ChatOption::RESUME => null, ChatOption::RESUME_ANSWER => 'from the options']));

        $this->assertSame('The user answered: from the argument', $this->body($http, 1)['messages'][2]['content']);
    }

    public function testACompletedResultKeepsItsParts(): void {
        $image = ContentPart::imageBase64(base64_encode('png'), 'image/png');
        $chart = new Tool('chart', 'chart', ['type' => 'object', 'properties' => new \stdClass()], fn (): ToolResponse => ToolResponse::withImages('A chart.', [$image]));
        [$client] = $this->client([$this->toolCalls([['c1', 'chart', '{}'], ['c2', 'choose', '{}']], 1, 1), $this->text('ok', 1, 1)]);
        $tools = [$chart, $this->asking('choose')];
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();
        $strategy = new class implements ContextWindowStrategyInterface {
            public array $messages = [];

            public function getReservedTokens(): int {
                return 0;
            }

            public function truncate(array $messages, int $maxTokens, array $tools = []): array {
                $this->messages = $messages;

                return $messages;
            }
        };
        $client->setContextWindowStrategy($strategy);

        $client->resume($paused, 'x', $this->options($tools));

        $this->assertSame([$image], $strategy->messages[2]->getToolResult()->getParts());
    }

    // ---- ChatOption::RESUME ------------------------------------------------------------------

    public function testAStoredArrayCanBePassedDirectly(): void {
        [$client] = $this->client([$this->toolCalls([['c1', 'choose', '{}']], 1, 1), $this->text('from array', 1, 1)]);
        $tools = [$this->asking('choose')];
        $stored = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun()->toArray();

        $response = $client->chat([], $this->options($tools, [ChatOption::RESUME => $stored, ChatOption::RESUME_ANSWER => 'x']));

        $this->assertSame('from array', $response->getMessage()->getContent());
    }

    public function testANullStateIsANormalCall(): void {
        [$client, $http] = $this->client([$this->text('normal', 1, 1)]);

        $response = $client->chat([new Message('user', 'Hi')], [ChatOption::RESUME => null]);

        $this->assertSame('normal', $response->getMessage()->getContent());
        $this->assertSame('Hi', $this->body($http, 0)['messages'][0]['content']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidResumeOptions(): array {
        return [
            'a state that is a string' => [[ChatOption::RESUME => 'state', ChatOption::RESUME_ANSWER => 'x'], 'resume'],
            'a state that is another object' => [[ChatOption::RESUME => new \stdClass(), ChatOption::RESUME_ANSWER => 'x'], 'resume'],
            'an answer without a state' => [[ChatOption::RESUME_ANSWER => 'x'], 'resume_answer'],
            'an answer with a null state' => [[ChatOption::RESUME => null, ChatOption::RESUME_ANSWER => 'x'], 'resume_answer'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidResumeOptions')]
    public function testInvalidResumeOptionsAreRejectedBeforeAnyRequest(array $options, string $option): void {
        [$client, $http] = $this->client([]);

        try {
            $client->chat([], $options);
            $this->fail('expected InvalidConfigException');
        } catch (InvalidConfigException $e) {
            $this->assertSame($option, $e->getOptionName());
            $this->assertCount(0, $http->getRequests());
        }
    }

    public function testAStateWithoutAnAnswerIsRejected(): void {
        [$client, $http, $paused, $tools] = $this->pausedOn(['c1' => 'choose']);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage("needs the user's answer in ChatOption::RESUME_ANSWER");

        $client->chat([], $this->options($tools, [ChatOption::RESUME => $paused]));
    }

    public function testAnswersMustBeStrings(): void {
        [$client, , $paused, $tools] = $this->pausedOn(['c1' => 'choose']);

        foreach ([5, ['c1' => 5], ['c1' => null]] as $answer) {
            try {
                $client->chat([], $this->options($tools, [ChatOption::RESUME => $paused, ChatOption::RESUME_ANSWER => $answer]));
                $this->fail('expected InvalidConfigException for '.json_encode($answer));
            } catch (InvalidConfigException $e) {
                $this->assertSame('resume_answer', $e->getOptionName());
            }
        }
    }

    public function testMessagesCannotBeGivenTogetherWithAState(): void {
        [$client, $http, $paused, $tools] = $this->pausedOn(['c1' => 'choose']);

        try {
            $client->chat([new Message('user', 'extra')], $this->options($tools, [ChatOption::RESUME => $paused, ChatOption::RESUME_ANSWER => 'x']));
            $this->fail('expected InvalidConfigException');
        } catch (InvalidConfigException $e) {
            $this->assertStringContainsString('carries the conversation', $e->getMessage());
            $this->assertCount(1, $http->getRequests());
        }
    }

    public function testAResumeNeedsTheToolLoop(): void {
        [$client, $http, $paused, $tools] = $this->pausedOn(['c1' => 'choose']);

        foreach ([[ChatOption::TOOLS => $tools], [ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::TOOLS => []]] as $options) {
            try {
                $client->resume($paused, 'x', $options);
                $this->fail('expected InvalidConfigException');
            } catch (InvalidConfigException $e) {
                $this->assertStringContainsString('AUTO_EXECUTE_TOOLS', $e->getMessage());
            }
        }

        $this->assertCount(1, $http->getRequests());
    }

    public function testOnlyATopLevelRunCanBeResumed(): void {
        [$client, , $paused, $tools] = $this->pausedOn(['c1' => 'choose']);

        $this->expectException(InvalidConfigException::class);

        $client->resume($paused, 'x', $this->options($tools, [ChatOption::RUN_CONTEXT => RunContext::root()->child('agent')]));
    }

    // ---- the checks on every resume ---------------------------------------------------------

    public function testAStringAnswerForSeveralQuestionsIsAMissingAnswer(): void {
        [$client, $http, $paused, $tools] = $this->pausedOn(['c1' => 'a', 'c2' => 'b']);

        $this->expectResumeFailure(ResumeStateException::REASON_MISSING_ANSWER, 'asks 2 questions (c1, c2)', fn () => $client->resume($paused, 'one answer', $this->options($tools)));
        $this->assertCount(1, $http->getRequests());
    }

    public function testAMissingAnswerIsRejected(): void {
        [$client, , $paused, $tools] = $this->pausedOn(['c1' => 'a', 'c2' => 'b']);

        $this->expectResumeFailure(ResumeStateException::REASON_MISSING_ANSWER, 'c2', fn () => $client->resume($paused, ['c1' => 'x'], $this->options($tools)));
    }

    public function testAnAnswerForACallThatAskedNothingIsRejected(): void {
        [$client, , $paused, $tools] = $this->pausedOn(['c1' => 'a']);

        $this->expectResumeFailure(ResumeStateException::REASON_UNKNOWN_ANSWER, 'c9', fn () => $client->resume($paused, ['c1' => 'x', 'c9' => 'y'], $this->options($tools)));
    }

    public function testAToolThatIsNoLongerAvailableIsRejected(): void {
        [$client, $http, $paused] = $this->pausedOn(['c1' => 'choose']);

        $this->expectResumeFailure(ResumeStateException::REASON_TOOL_NOT_AVAILABLE, 'choose', fn () => $client->resume($paused, 'x', $this->options([$this->plain('other', 'x')])));
        $this->assertCount(1, $http->getRequests());
    }

    // ---- the pieces --------------------------------------------------------------------------

    public function testLazyToolForwardsTheAnswerToAnInputAwareTool(): void {
        $inner = $this->inputAware('delete', fn (array $a, string $answer): string => "handled $answer");
        $lazy = new LazyTool('delete', 'Delete', [], fn () => $inner);

        $this->assertSame('handled yes', $lazy->executeWithAnswer(['x' => 1], 'yes', RunContext::root()));
        $this->assertSame([['x' => 1], 'yes'], $inner->lastAnswer);
    }

    public function testLazyToolGivesTheDefaultResultForOtherTools(): void {
        $lazy = new LazyTool('choose', 'Choose', [], fn () => $this->plain('choose', 'x'));

        $this->assertSame('The user answered: billing', $lazy->executeWithAnswer([], 'billing', RunContext::root()));
    }

    public function testLazyToolInsideTheLoopReachesTheInputAwareTool(): void {
        $inner = $this->inputAware('delete', fn (array $a, string $answer): string => 'Deleted');
        $lazy = new LazyTool('delete', 'Delete', ['type' => 'object', 'properties' => new \stdClass()], fn () => $inner);
        [$client, $http] = $this->client([$this->toolCalls([['c1', 'delete', '{}']], 1, 1), $this->text('ok', 1, 1)]);
        $paused = $client->chat([new Message('user', 'Hi')], $this->options([$lazy]))->getPausedRun();

        $client->resume($paused, 'yes', $this->options([$lazy]));

        $this->assertSame('Deleted', $this->body($http, 1)['messages'][2]['content']);
    }

    public function testRunStatsAreRestoredFromAPausedRun(): void {
        $result = new RunResult('a', 'm', null, 1, [], 1);

        $stats = RunStats::restore(['agent_calls' => 3, 'calls_by_agent' => ['a' => 2, 'b' => 1], 'max_depth' => 2, 'max_agent_calls' => 5], [$result]);

        $this->assertSame(3, $stats->getAgentCalls());
        $this->assertSame(2, $stats->getAgentCallsOf('a'));
        $this->assertSame(2, $stats->getMaxDepth());
        $this->assertSame(5, $stats->getMaxAgentCalls());
        $this->assertSame([$result], $stats->getResults());
        $this->assertSame(['agent_calls' => 3, 'calls_by_agent' => ['a' => 2, 'b' => 1], 'max_depth' => 2, 'max_agent_calls' => 5], $stats->toArray());
    }

    public function testRestoringIgnoresValuesOfTheWrongType(): void {
        $stats = RunStats::restore(['agent_calls' => 'x', 'calls_by_agent' => ['a' => 'y', 5 => 1], 'max_depth' => 'z'], []);

        $this->assertSame(['agent_calls' => 0, 'calls_by_agent' => [], 'max_depth' => null, 'max_agent_calls' => null], $stats->toArray());
    }

    public function testResumeOptionConstants(): void {
        $this->assertSame('resume', ChatOption::RESUME);
        $this->assertSame('resume_answer', ChatOption::RESUME_ANSWER);
        $this->assertSame('resumed', Status::RESUMED);
    }

    // ---- helpers -----------------------------------------------------------------------------

    private function expectResumeFailure(string $reason, string $mentions, callable $call): void {
        try {
            $call();
            $this->fail("expected ResumeStateException ($reason)");
        } catch (ResumeStateException $e) {
            $this->assertSame($reason, $e->getReason());
            $this->assertStringContainsString($mentions, $e->getMessage());
        }
    }

    /**
     * @param array<string, string> $calls Tool call id => name of an asking tool.
     */
    private function pausedOn(array $calls): array {
        $toolCalls = [];
        $tools = [];

        foreach ($calls as $id => $name) {
            $toolCalls[] = [$id, $name, '{}'];
            $tools[$name] = $this->asking($name);
        }
        [$client, $http] = $this->client([$this->toolCalls($toolCalls, 1, 1), $this->text('ok', 1, 1)]);
        $tools = array_values($tools);
        $paused = $client->chat([new Message('user', 'Hi')], $this->options($tools))->getPausedRun();

        return [$client, $http, $paused, $tools];
    }

    private function asking(string $name): Tool {
        return new Tool($name, $name, ['type' => 'object', 'properties' => new \stdClass()], fn (): ToolResponse => ToolResponse::needsInput("Question of $name?"));
    }

    private function inputAware(string $name, callable $onAnswer): ToolInterface {
        return new class ($name, $onAnswer) implements InputAwareToolInterface {
            public array $calls = [];
            public ?array $lastAnswer = null;

            public function __construct(private string $name, private $onAnswer) {
            }

            public function execute(array $arguments): string|ToolResponse {
                $this->calls[] = 'execute';

                return ToolResponse::needsInput('Sure?', ['yes', 'no']);
            }

            public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
                $this->calls[] = 'answer';
                $this->lastAnswer = [$arguments, $answer];

                return ($this->onAnswer)($arguments, $answer, $run);
            }

            public function getDescription(): string {
                return $this->name;
            }

            public function getName(): string {
                return $this->name;
            }

            public function getParameters(): array {
                return ['type' => 'object', 'properties' => new \stdClass()];
            }
        };
    }

    private function plain(string $name, string $result): Tool {
        return new Tool($name, $name, ['type' => 'object', 'properties' => new \stdClass()], fn (): string => $result);
    }

    private function body(FakeHttpClient $http, int $i): array {
        return json_decode($http->getRequests()[$i]->getBody(), true);
    }

    private function client(array $responses, ?array &$events = null): array {
        $events = [];
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context) use (&$events): void {
            $events[] = [$status, $context];
        }));

        return [$client, $http];
    }

    private function options(array $tools, array $extra = []): array {
        return array_merge([ChatOption::TOOLS => $tools, ChatOption::AUTO_EXECUTE_TOOLS => true], $extra);
    }

    private function text(string $text, int $prompt, int $completion): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion],
        ]));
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
