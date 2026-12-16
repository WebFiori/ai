<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Run\RunStats;

/**
 * RunStats: the mutable state shared by one run tree (ADR-0064).
 */
class RunStatsTest extends TestCase {
    public function testDefaultsHaveNoLimitsAndNothingRecorded(): void {
        $stats = new RunStats();

        $this->assertNull($stats->getMaxDepth());
        $this->assertNull($stats->getMaxAgentCalls());
        $this->assertSame(0, $stats->getAgentCalls());
        $this->assertSame([], $stats->getResults());
    }

    public function testLimitsAreKept(): void {
        $stats = new RunStats(2, 7);

        $this->assertSame(2, $stats->getMaxDepth());
        $this->assertSame(7, $stats->getMaxAgentCalls());
    }

    public function testRecordAgentCallCountsAndReturnsTheNewTotal(): void {
        $stats = new RunStats();

        $this->assertSame(1, $stats->recordAgentCall());
        $this->assertSame(2, $stats->recordAgentCall());
        $this->assertSame(2, $stats->getAgentCalls());
    }

    public function testResultsKeepTheirOrder(): void {
        $stats = new RunStats();
        $first = new RunResult('a', 'm', null, 1, [], 1);
        $second = new RunResult('b', 'm', null, 1, [], 1);

        $stats->addResult($first);
        $stats->addResult($second);

        $this->assertSame([$first, $second], $stats->getResults());
    }
}
