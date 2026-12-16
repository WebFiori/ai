<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Tool\AgentProfile;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\DomainBoundaries;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Tests\Ai\Tool\CapturingMockProvider;

/**
 * Tools chosen at call time and hooks around each agent run (issue #219).
 */
class AgentRunHooksTest extends TestCase {
    public function testAfterHookRunsWhenTheBeforeHookThrows(): void {
        $sub = new CapturingMockProvider('sub', 'answer');
        $after = null;
        $agent = new AgentTool('a', 'A', $sub, 'x');
        $agent->setRunHooks(
            function (): void
            {
                throw new \LogicException('setup failed');
            },
            function (array $arguments, RunContext $run, ?RunResult $result, ?\Throwable $error) use (&$after): void
            {
                $after = [$result, $error];
            }
        );

        try {
            $agent->execute(['task' => 't']);
            $this->fail('the hook failure must propagate');
        } catch (\LogicException $e) {
            $this->assertSame('setup failed', $e->getMessage());
            $this->assertSame(0, $sub->callCount, 'the sub-agent must not run');
            $this->assertNull($after[0], 'no run started, so no result');
            $this->assertSame($e, $after[1]);
        }
    }

    public function testAfterHookRunsWhenTheRunFailsAndTheFailureStillPropagates(): void {
        $after = null;
        $http = new FakeHttpClient();
        $http->addResponse(new HttpResponse(500, [], json_encode(['error' => ['message' => 'down']])));
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $agent = new AgentTool('a', 'A', $client, 'x');
        $agent->setRunHooks(null, function (array $arguments, RunContext $run, ?RunResult $result, ?\Throwable $error) use (&$after): void
        {
            $after = [$result, $error];
        });

        try {
            $agent->execute(['task' => 't']);
            $this->fail('the failure must propagate');
        } catch (\Throwable $e) {
            $this->assertNotNull($after, 'the after hook must run');
            $this->assertSame($e, $after[1]);
            $this->assertNotNull($after[0], 'a failed run still has a result');
            $this->assertNotNull($after[0]->getError());
        }
    }

    public function testHooksCanRestoreAmbientStateOfNestedRuns(): void {
        $current = [];
        $seenByTool = [];
        $lookup = new Tool('who', 'Who is asking', ['type' => 'object', 'properties' => []], function () use (&$current, &$seenByTool): string
        {
            $seenByTool[] = end($current);

            return 'ok';
        });
        $http = new FakeHttpClient();
        $http->addResponse(new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 's1', 'type' => 'function', 'function' => ['name' => 'who', 'arguments' => '{}']],
            ]], 'finish_reason' => 'tool_calls']],
        ])));
        $http->addResponse(new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']],
        ])));
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $agent = new AgentTool('billing', 'Billing', $client, new AgentProfile(identity: 'x', tools: [$lookup]));
        $agent->setRunHooks(
            function () use (&$current): void
            {
                $current[] = 'billing';
            },
            function () use (&$current): void
            {
                array_pop($current);
            }
        );

        $agent->execute(['task' => 't']);

        $this->assertSame(['billing'], $seenByTool, 'the tool saw the state the hook set up');
        $this->assertSame([], $current, 'the after hook restored it');
    }

    public function testHooksDoNotRunWhenTheBoundaryBlocksTheTask(): void {
        $ran = [];
        $profile = new AgentProfile(
            identity: 'x',
            domainBoundaries: new DomainBoundaries(blockPatterns: ['weather'], redirectTemplate: 'Outside my focus.'),
        );
        $agent = new AgentTool('a', 'A', new CapturingMockProvider(), $profile);
        $agent->setRunHooks(function () use (&$ran): void
        {
            $ran[] = 'before';
        }, function () use (&$ran): void
        {
            $ran[] = 'after';
        });

        $this->assertSame('Outside my focus.', $agent->execute(['task' => 'the weather']));
        $this->assertSame([], $ran);
    }

    public function testHooksReceiveTheRunAndTheAfterHookGetsTheResult(): void {
        $calls = [];
        $agent = new AgentTool('a', 'A', new CapturingMockProvider('sub', 'answer'), 'x');
        $agent->setRunHooks(
            function (array $arguments, RunContext $run) use (&$calls): void
            {
                $calls['before'] = [$arguments, $run];
            },
            function (array $arguments, RunContext $run, ?RunResult $result, ?\Throwable $error) use (&$calls): void
            {
                $calls['after'] = [$arguments, $run, $result, $error];
            }
        );
        $run = RunContext::root()->withToolCall('c1');

        $agent->executeInRun(['task' => 't'], $run);

        $this->assertSame([['task' => 't'], $run], $calls['before']);
        [$arguments, $afterRun, $result, $error] = $calls['after'];
        $this->assertSame(['task' => 't'], $arguments);
        $this->assertSame($run, $afterRun);
        $this->assertInstanceOf(RunResult::class, $result);
        $this->assertSame('a', $result->getAgent());
        $this->assertSame([$result], $run->getStats()->getResults(), 'the hook sees the result that was reported');
        $this->assertNull($error);
    }

    // ---- run hooks ---------------------------------------------------------------

    public function testHooksRunAroundTheRunInOrder(): void {
        $log = [];
        $sub = new class('sub', 'answer') extends CapturingMockProvider
        {
            public array $log = [];

            public function chat(array $messages, array $options = []): \WebFiori\Ai\ChatResponse {
                $this->log[] = 'chat';

                return parent::chat($messages, $options);
            }
        };
        $agent = new AgentTool('a', 'A', $sub, 'x');
        $agent->setRunHooks(
            function () use ($sub): void
            {
                $sub->log[] = 'before';
            },
            function () use ($sub): void
            {
                $sub->log[] = 'after';
            }
        );

        $this->assertSame('answer', $agent->execute(['task' => 't']));
        $this->assertSame(['before', 'chat', 'after'], $sub->log);
    }

    public function testOnlyOneHookCanBeSetAndHooksCanBeRemoved(): void {
        $ran = [];
        $agent = new AgentTool('a', 'A', new CapturingMockProvider('sub', 'ok'), 'x');
        $agent->setRunHooks(function () use (&$ran): void
        {
            $ran[] = 'before';
        }, null);

        $agent->execute(['task' => 't']);
        $this->assertSame(['before'], $ran);

        $agent->setRunHooks(null, null);
        $agent->execute(['task' => 't']);
        $this->assertSame(['before'], $ran, 'removed hooks do not run');
    }

    public function testRemovingTheResolverRestoresTheProfileTools(): void {
        $sub = new CapturingMockProvider('sub', 'ok');
        $profileTool = $this->tool('from_profile');
        $agent = new AgentTool('a', 'A', $sub, new AgentProfile(identity: 'x', tools: [$profileTool]));
        $agent->setToolsResolver(fn (): array => []);
        $agent->setToolsResolver(null);

        $agent->execute(['task' => 't']);

        $this->assertSame([$profileTool], $sub->lastOptions[ChatOption::TOOLS]);
    }

    public function testResolverCanGiveEachCallerDifferentTools(): void {
        $sub = new CapturingMockProvider('sub', 'ok');
        $admin = $this->tool('delete');
        $agent = new AgentTool('a', 'A', $sub, 'x');
        $agent->setToolsResolver(fn (array $arguments): array => $arguments['task'] === 'as admin' ? [$admin] : []);

        $agent->execute(['task' => 'as admin']);
        $this->assertSame([$admin], $sub->lastOptions[ChatOption::TOOLS]);

        $agent->execute(['task' => 'as guest']);
        $this->assertArrayNotHasKey(ChatOption::TOOLS, $sub->lastOptions, 'no tools: the sub-agent gets none');
    }

    public function testResolverCanStopAgentsFromNestingInsideTheLoop(): void {
        $inner = new AgentTool('inner', 'Inner', new CapturingMockProvider('inner', 'x'), 'Inner.');
        $plain = $this->tool('plain');
        $sub = new CapturingMockProvider('sub', 'ok');
        $agent = new AgentTool('outer', 'Outer', $sub, new AgentProfile(identity: 'x', tools: [$inner, $plain]));
        $agent->setToolsResolver(fn (): array => array_filter(
            $agent->getProfile()->getTools(),
            fn ($t) => !$t instanceof AgentTool
        ));

        $agent->execute(['task' => 't']);

        $this->assertSame([$plain], $sub->lastOptions[ChatOption::TOOLS]);
    }

    public function testResolverReceivesTheArgumentsAndTheRunOfEachCall(): void {
        $seen = [];
        $agent = new AgentTool('a', 'A', new CapturingMockProvider('sub', 'ok'), 'x');
        $agent->setToolsResolver(function (array $arguments, RunContext $run) use (&$seen): array
        {
            $seen[] = [$arguments, $run];

            return [];
        });
        $first = RunContext::root()->withToolCall('c1');
        $second = RunContext::root()->withToolCall('c2');

        $agent->executeInRun(['task' => 'one'], $first);
        $agent->executeInRun(['task' => 'two'], $second);

        $this->assertSame([['task' => 'one'], $first], $seen[0]);
        $this->assertSame([['task' => 'two'], $second], $seen[1]);
    }

    public function testResolverThatDoesNotReturnAnArrayFails(): void {
        $agent = new AgentTool('a', 'A', new CapturingMockProvider(), 'x');
        $agent->setToolsResolver(fn () => 'not tools');

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('agent "a" must return an array of tools');

        $agent->execute(['task' => 't']);
    }

    public function testResolverThatReturnsSomethingThatIsNotAToolFails(): void {
        $agent = new AgentTool('a', 'A', new CapturingMockProvider(), 'x');
        $agent->setToolsResolver(fn (): array => [$this->tool('ok'), 'oops']);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('returned a value that is not a tool');

        $agent->execute(['task' => 't']);
    }

    public function testResolverToolsReplaceTheProfileTools(): void {
        $sub = new CapturingMockProvider('sub', 'ok');
        $resolved = $this->tool('resolved');
        $agent = new AgentTool('a', 'A', $sub, new AgentProfile(identity: 'x', tools: [$this->tool('from_profile')]));
        $agent->setToolsResolver(fn (): array => ['key' => $resolved]);

        $agent->execute(['task' => 't']);

        $this->assertSame([$resolved], $sub->lastOptions[ChatOption::TOOLS], 'the list is re-indexed');
    }
    // ---- tools resolver ----------------------------------------------------------

    public function testWithoutAResolverTheProfileToolsAreUsed(): void {
        $sub = new CapturingMockProvider('sub', 'ok');
        $tool = $this->tool('from_profile');
        $agent = new AgentTool('a', 'A', $sub, new AgentProfile(identity: 'x', tools: [$tool]));

        $agent->execute(['task' => 't']);

        $this->assertSame([$tool], $sub->lastOptions[ChatOption::TOOLS]);
        $this->assertTrue($sub->lastOptions[ChatOption::AUTO_EXECUTE_TOOLS]);
    }

    private function tool(string $name): Tool {
        return new Tool($name, $name, ['type' => 'object', 'properties' => []], fn (): string => 'ok');
    }
}
