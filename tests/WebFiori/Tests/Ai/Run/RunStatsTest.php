<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\Run\RunLimit;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Run\RunStats;

/**
 * RunStats: the mutable state shared by one run tree (ADR-0064).
 */
class RunStatsTest extends TestCase {
    public function testCallLimitRefusesOnceTheMaximumWasUsed(): void {
        $stats = new RunStats(null, 2);
        $stats->recordAgentCall('a');
        $this->assertNull($stats->findExceededLimit(1, 'b'));

        $stats->recordAgentCall('b');
        $limit = $stats->findExceededLimit(1, 'c');

        $this->assertSame(RunLimit::CALLS, $limit->getLimit());
        $this->assertSame(2, $limit->getMax());
    }
    public function testDefaultsHaveNoLimitsAndNothingRecorded(): void {
        $stats = new RunStats();

        $this->assertNull($stats->getMaxDepth());
        $this->assertNull($stats->getMaxAgentCalls());
        $this->assertSame(0, $stats->getAgentCalls());
        $this->assertSame([], $stats->getResults());
    }

    public function testDepthIsCheckedBeforeCallsAndCallsBeforeThePerAgentLimit(): void {
        $stats = new RunStats(1, 1);
        $stats->recordAgentCall('a');

        $this->assertSame(RunLimit::DEPTH, $stats->findExceededLimit(2, 'a', 1)->getLimit());
        $this->assertSame(RunLimit::CALLS, $stats->findExceededLimit(1, 'a', 1)->getLimit());
    }

    public function testDepthLimitAllowsTheMaximumAndRefusesDeeper(): void {
        $stats = new RunStats(2);

        $this->assertNull($stats->findExceededLimit(2, 'a'));
        $limit = $stats->findExceededLimit(3, 'a');
        $this->assertSame(RunLimit::DEPTH, $limit->getLimit());
        $this->assertSame(2, $limit->getMax());
    }

    public function testDepthLimitAppliesToRunsThatAreNotAgents(): void {
        $stats = new RunStats(1, 0);

        $this->assertNull($stats->findExceededLimit(1), 'a non-agent run is not counted against the call limit');
        $this->assertSame(RunLimit::DEPTH, $stats->findExceededLimit(2)->getLimit());
    }

    public function testLimitsAreKept(): void {
        $stats = new RunStats(2, 7);

        $this->assertSame(2, $stats->getMaxDepth());
        $this->assertSame(7, $stats->getMaxAgentCalls());
    }

    public function testNoLimitIsExceededWithoutLimits(): void {
        $stats = new RunStats();
        $stats->recordAgentCall('a');

        $this->assertNull($stats->findExceededLimit(50, 'a', null));
    }

    public function testPerAgentLimitCountsOnlyThatAgent(): void {
        $stats = new RunStats();
        $stats->recordAgentCall('a');
        $stats->recordAgentCall('b');
        $stats->recordAgentCall('b');

        $this->assertNull($stats->findExceededLimit(1, 'a', 2));
        $limit = $stats->findExceededLimit(1, 'b', 2);
        $this->assertSame(RunLimit::AGENT_CALLS, $limit->getLimit());
        $this->assertSame(2, $limit->getMax());
    }

    public function testRecordAgentCallCountsTheTotalAndPerAgent(): void {
        $stats = new RunStats();

        $this->assertSame(1, $stats->recordAgentCall('a'));
        $this->assertSame(2, $stats->recordAgentCall('b'));
        $this->assertSame(3, $stats->recordAgentCall('a'));
        $this->assertSame(3, $stats->getAgentCalls());
        $this->assertSame(2, $stats->getAgentCallsOf('a'));
        $this->assertSame(1, $stats->getAgentCallsOf('b'));
        $this->assertSame(0, $stats->getAgentCallsOf('never'));
    }

    public function testResultsKeepTheirOrder(): void {
        $stats = new RunStats();
        $first = new RunResult('a', 'm', null, 1, [], 1);
        $second = new RunResult('b', 'm', null, 1, [], 1);

        $stats->addResult($first);
        $stats->addResult($second);

        $this->assertSame([$first, $second], $stats->getResults());
    }

    public function testZeroLimitsRefuseTheFirstRun(): void {
        $this->assertSame(RunLimit::DEPTH, (new RunStats(0))->findExceededLimit(1)->getLimit());
        $this->assertSame(RunLimit::CALLS, (new RunStats(null, 0))->findExceededLimit(1, 'a')->getLimit());
        $this->assertSame(RunLimit::AGENT_CALLS, (new RunStats())->findExceededLimit(1, 'a', 0)->getLimit());
    }
}
