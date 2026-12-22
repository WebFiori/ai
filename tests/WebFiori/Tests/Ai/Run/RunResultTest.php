<?php
namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CostResult;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Usage;

/**
 * RunResult: the serializable outcome of a nested run (ADR-0064, section 6).
 */
class RunResultTest extends TestCase {
    public function testCostDefaultsToNullAndBadCostDataIsIgnored(): void {
        $this->assertNull((new RunResult('a', 'm', null, 1, [], 1))->getCost());
        $this->assertNull(RunResult::fromArray(['cost' => 'broken'])->getCost());
        $this->assertNull(RunResult::fromArray([])->getCost());
    }

    public function testCostIsKeptWrittenAndRestored(): void {
        $cost = new CostResult(0.5, 0.25, 'gpt-4o', 'EUR', 0.1, 0.05);
        $result = new RunResult('a', 'm', null, 1, [], 1, null, $cost);

        $this->assertSame($cost, $result->getCost());
        $this->assertSame($cost->toArray(), $result->toArray()['cost']);
        $this->assertEquals($cost, RunResult::fromArray($result->toArray())->getCost());
    }
    public function testErrorDefaultsToNullAndIsKeptWhenGiven(): void {
        $ok = new RunResult('a', 'm', null, 1, [], 1);
        $failed = new RunResult('a', '', new Usage(5, 1), 2, [], 1, 'provider said no');

        $this->assertNull($ok->getError());
        $this->assertSame('provider said no', $failed->getError());
        $this->assertSame('provider said no', $failed->toArray()['error']);
    }
    public function testFromArrayIgnoresUsageThatIsNotAnArray(): void {
        $restored = RunResult::fromArray(['usage' => 'broken']);

        $this->assertNull($restored->getUsage());
    }

    public function testFromArrayNormalizesToolCallEntries(): void {
        $restored = RunResult::fromArray(['tool_calls' => [['name' => 'lookup', 'ok' => 1], []]]);

        $this->assertSame([['name' => 'lookup', 'ok' => true], ['name' => '', 'ok' => false]], $restored->getToolCalls());
    }

    public function testFromArrayOfOldOrEmptyDataFallsBackToEmptyValues(): void {
        $restored = RunResult::fromArray([]);

        $this->assertSame('', $restored->getAgent());
        $this->assertSame('', $restored->getModel());
        $this->assertNull($restored->getUsage());
        $this->assertSame(0, $restored->getRequestCount());
        $this->assertSame([], $restored->getToolCalls());
        $this->assertSame(0, $restored->getDurationMs());
    }

    public function testFromArrayRestoresNullUsage(): void {
        $restored = RunResult::fromArray((new RunResult('a', 'm', null, 1, [], 1))->toArray());

        $this->assertNull($restored->getUsage());
    }

    public function testFromArrayRestoresTheError(): void {
        $restored = RunResult::fromArray((new RunResult('a', '', null, 2, [], 1, 'boom'))->toArray());

        $this->assertSame('boom', $restored->getError());
    }

    public function testFromArrayRestoresWhatToArrayWrote(): void {
        $original = new RunResult('billing', 'gpt-4o', new Usage(100, 20, 40, 10), 3, [['name' => 'lookup', 'ok' => true], ['name' => 'save', 'ok' => false]], 250);

        $restored = RunResult::fromArray($original->toArray());

        $this->assertEquals($original, $restored);
        $this->assertSame($original->toArray(), $restored->toArray());
    }

    public function testFromArrayWithoutErrorLoadsAsNoError(): void {
        $data = (new RunResult('a', 'm', null, 1, [], 1))->toArray();
        unset($data['error']);

        $this->assertNull(RunResult::fromArray($data)->getError());
    }
    public function testGettersReturnWhatWasGiven(): void {
        $usage = new Usage(100, 20);
        $calls = [['name' => 'lookup', 'ok' => true], ['name' => 'save', 'ok' => false]];

        $result = new RunResult('billing', 'gpt-4o', $usage, 3, $calls, 250);

        $this->assertSame('billing', $result->getAgent());
        $this->assertSame('gpt-4o', $result->getModel());
        $this->assertSame($usage, $result->getUsage());
        $this->assertSame(3, $result->getRequestCount());
        $this->assertSame($calls, $result->getToolCalls());
        $this->assertSame(250, $result->getDurationMs());
    }

    public function testToArrayHasTheDocumentedShape(): void {
        $result = new RunResult('billing', 'gpt-4o', new Usage(100, 20, 40, 10), 3, [['name' => 'lookup', 'ok' => true]], 250);

        $this->assertSame([
            'agent' => 'billing',
            'model' => 'gpt-4o',
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20, 'cached_tokens' => 40, 'cache_write_tokens' => 10],
            'request_count' => 3,
            'tool_calls' => [['name' => 'lookup', 'ok' => true]],
            'duration_ms' => 250,
            'error' => null,
            'cost' => null,
            'time_limited' => false,
        ], $result->toArray());
    }

    public function testToArrayWritesNullUsageWhenNoneWasReported(): void {
        $result = new RunResult('billing', 'gpt-4o', null, 1, [], 5);

        $this->assertNull($result->toArray()['usage']);
    }
}
