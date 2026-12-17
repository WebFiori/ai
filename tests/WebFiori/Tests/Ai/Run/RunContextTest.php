<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\Cancellation\CancellationTokenSource;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunStats;

/**
 * RunContext: immutable per-run state with parent links and shared stats (ADR-0064).
 */
class RunContextTest extends TestCase {
    public function testChildIsOneLevelDeeperAndLinkedToItsParent(): void {
        $parent = RunContext::root();
        $inCall = $parent->withToolCall('call_7');

        $child = $inCall->child('billing');

        $this->assertSame(1, $child->getDepth());
        $this->assertSame('billing', $child->getAgent());
        $this->assertSame($parent->getRunId(), $child->getParentRunId());
        $this->assertSame('call_7', $child->getParentToolCallId());
        $this->assertNotSame($parent->getRunId(), $child->getRunId());
        $this->assertNull($child->getToolCallId(), 'the child has not started a tool call yet');
    }

    public function testChildSharesTokenAndStatsWithItsParent(): void {
        $token = (new CancellationTokenSource())->getToken();
        $parent = RunContext::root($token);

        $child = $parent->child('billing');

        $this->assertSame($token, $child->getCancellationToken());
        $this->assertSame($parent->getStats(), $child->getStats());
    }

    public function testChildTraceDoesNotCountTheParentsRequests(): void {
        $parent = RunContext::root();
        $child = $parent->child('a');

        $parent->getTrace()->recordRequest();
        $child->getTrace()->recordRequest();
        $child->getTrace()->recordRequest();

        $this->assertSame(1, $parent->getTrace()->getRequestCount());
        $this->assertSame(2, $child->getTrace()->getRequestCount());
    }

    public function testChildWithAnAgentNameCountsAsAnAgentCall(): void {
        $parent = RunContext::root();

        $parent->child('billing');
        $this->assertSame(1, $parent->getStats()->getAgentCalls());

        $parent->child('support');
        $this->assertSame(2, $parent->getStats()->getAgentCalls());
    }

    public function testChildWithoutAnAgentNameOnlyAddsDepth(): void {
        $parent = RunContext::root();

        $child = $parent->child();

        $this->assertSame(1, $child->getDepth());
        $this->assertNull($child->getAgent());
        $this->assertSame(0, $parent->getStats()->getAgentCalls(), 'a helper chat() must not use up the agent budget');
    }

    public function testChildWithoutAToolCallHasNoParentToolCall(): void {
        $child = RunContext::root()->child('billing');

        $this->assertNull($child->getParentToolCallId());
    }

    public function testDepthAndParentChainFollowNesting(): void {
        $top = RunContext::root();
        $mid = $top->withToolCall('a')->child('mid');
        $leaf = $mid->withToolCall('b')->child();

        $this->assertSame(2, $leaf->getDepth());
        $this->assertSame($mid->getRunId(), $leaf->getParentRunId());
        $this->assertSame('b', $leaf->getParentToolCallId());
        $this->assertSame($top->getStats(), $leaf->getStats());
        $this->assertSame(1, $top->getStats()->getAgentCalls(), 'only the agent child is counted');
    }

    public function testEveryRunHasItsOwnTrace(): void {
        $parent = RunContext::root();
        $child = $parent->child('a');

        $this->assertNotSame($parent->getTrace(), $child->getTrace());
        $this->assertNotSame($child->getTrace(), $parent->child('b')->getTrace());
    }
    public function testRootIsTheTopLevelRun(): void {
        $run = RunContext::root();

        $this->assertSame(0, $run->getDepth());
        $this->assertNull($run->getAgent());
        $this->assertNull($run->getParentRunId());
        $this->assertNull($run->getParentToolCallId());
        $this->assertNull($run->getToolCallId());
        $this->assertNull($run->getCancellationToken());
        $this->assertSame(0, $run->getStats()->getAgentCalls());
    }

    public function testRootKeepsTheGivenTokenAndStats(): void {
        $token = (new CancellationTokenSource())->getToken();
        $stats = new RunStats(3, 5);

        $run = RunContext::root($token, $stats);

        $this->assertSame($token, $run->getCancellationToken());
        $this->assertSame($stats, $run->getStats());
    }

    public function testRunIdsAreSixteenHexCharactersAndUnique(): void {
        $ids = [];

        for ($i = 0; $i < 20; $i++) {
            $id = RunContext::root()->getRunId();
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $id);
            $ids[$id] = true;
        }

        $this->assertCount(20, $ids, 'every root run must get its own id');
    }

    public function testToolCallCopiesShareTheTraceOfTheirRun(): void {
        $run = RunContext::root();

        $run->withToolCall('call_1')->getTrace()->recordRequest();
        $run->withToolCall('call_2')->getTrace()->recordToolCall('lookup', true);

        $this->assertSame(1, $run->getTrace()->getRequestCount());
        $this->assertSame([['name' => 'lookup', 'ok' => true]], $run->getTrace()->getToolCalls());
    }

    public function testWithToolCallDoesNotChangeTheOriginal(): void {
        $run = RunContext::root();

        $copy = $run->withToolCall('call_1');

        $this->assertNull($run->getToolCallId(), 'the context is immutable');
        $this->assertNotSame($run, $copy);
    }

    public function testWithToolCallSetsOnlyTheToolCallId(): void {
        $token = (new CancellationTokenSource())->getToken();
        $parent = RunContext::root($token);
        $child = $parent->withToolCall('call_1')->child('writer');

        $copy = $child->withToolCall('call_2');

        $this->assertSame('call_2', $copy->getToolCallId());
        $this->assertSame($child->getRunId(), $copy->getRunId());
        $this->assertSame($child->getDepth(), $copy->getDepth());
        $this->assertSame('writer', $copy->getAgent());
        $this->assertSame($child->getParentRunId(), $copy->getParentRunId());
        $this->assertSame('call_1', $copy->getParentToolCallId());
        $this->assertSame($token, $copy->getCancellationToken());
        $this->assertSame($child->getStats(), $copy->getStats());
    }
}
