<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CostResult;
use WebFiori\Ai\Run\RunTrace;
use WebFiori\Ai\Usage;

/**
 * RunTrace: what one run did (ADR-0064).
 */
class RunTraceTest extends TestCase {
    public function testCostIsNullWhenNoRequestHadACost(): void {
        $trace = new RunTrace();
        $this->assertNull($trace->getCost());

        $trace->recordCost(null);
        $this->assertNull($trace->getCost());
    }

    public function testCostIsTheSumOfTheRecordedRequestsAndSkipsUnknownOnes(): void {
        $trace = new RunTrace();

        $trace->recordCost(new CostResult(1.0, 0.5, 'm'));
        $trace->recordCost(null);
        $trace->recordCost(new CostResult(2.0, 1.0, 'm'));

        $this->assertEquals(new CostResult(3.0, 1.5, 'm'), $trace->getCost());
    }
    public function testCountsRequests(): void {
        $trace = new RunTrace();

        $trace->recordRequest();
        $trace->recordRequest();
        $trace->recordRequest();

        $this->assertSame(3, $trace->getRequestCount());
    }

    public function testKeepsToolCallsInOrderWithTheirOutcome(): void {
        $trace = new RunTrace();

        $trace->recordToolCall('lookup', true);
        $trace->recordToolCall('save', false);
        $trace->recordToolCall('lookup', true);

        $this->assertSame([
            ['name' => 'lookup', 'ok' => true],
            ['name' => 'save', 'ok' => false],
            ['name' => 'lookup', 'ok' => true],
        ], $trace->getToolCalls());
    }
    public function testStartsEmpty(): void {
        $trace = new RunTrace();

        $this->assertSame(0, $trace->getRequestCount());
        $this->assertSame([], $trace->getToolCalls());
    }

    public function testUsageIsNullWhenNothingWasRecorded(): void {
        $trace = new RunTrace();
        $this->assertNull($trace->getUsage());

        $trace->recordUsage(null);
        $this->assertNull($trace->getUsage());
    }

    public function testUsageIsTheSumOfTheRecordedRequestsAndSkipsMissingOnes(): void {
        $trace = new RunTrace();

        $trace->recordUsage(new Usage(100, 10, 40, 5));
        $trace->recordUsage(null);
        $trace->recordUsage(new Usage(200, 20));

        $this->assertEquals(new Usage(300, 30, 40, 5), $trace->getUsage());
    }
}
