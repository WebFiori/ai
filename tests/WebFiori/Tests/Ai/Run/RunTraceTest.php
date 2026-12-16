<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\Run\RunTrace;

/**
 * RunTrace: what one run did (ADR-0064).
 */
class RunTraceTest extends TestCase {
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
}
