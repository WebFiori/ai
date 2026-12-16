<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Tests\Ai;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\CostResult;
use WebFiori\Ai\Message;
use WebFiori\Ai\Tool\ToolCall;
use WebFiori\Ai\Usage;
use WebFiori\Ai\Run\RunResult;

/**
 * Unit tests for the ChatResponse class.
 *
 * @author Ibrahim
 */
class ChatResponseTest extends TestCase {
    /**
     * @test
     */
    public function testBasicResponse() {
        $message = new Message('assistant', 'PHP is a server-side language.');
        $usage = new Usage(10, 8);
        $response = new ChatResponse($message, 'gpt-4o', $usage, 'stop');

        $this->assertEquals('PHP is a server-side language.', $response->getMessage()->getContent());
        $this->assertEquals('assistant', $response->getMessage()->getRole());
        $this->assertEquals('gpt-4o', $response->getModel());
        $this->assertEquals('stop', $response->getFinishReason());
        $this->assertFalse($response->hasToolCalls());
    }

    /**
     * @test
     */
    public function testResponseWithNullOptionals() {
        $message = new Message('assistant', 'Hello');
        $response = new ChatResponse($message, 'gemini-1.5-pro');

        $this->assertNull($response->getUsage());
        $this->assertNull($response->getFinishReason());
    }

    /**
     * @test
     */
    public function testResponseWithToolCalls() {
        $toolCall = new ToolCall('call-1', 'search', ['query' => 'PHP']);
        $message = new Message('assistant', '', [$toolCall]);
        $response = new ChatResponse($message, 'gpt-4o', null, 'tool_calls');

        $this->assertTrue($response->hasToolCalls());
        $this->assertEquals('tool_calls', $response->getFinishReason());
    }

    /**
     * @test
     */
    public function testUsage() {
        $usage = new Usage(150, 89);

        $this->assertEquals(150, $usage->getPromptTokens());
        $this->assertEquals(89, $usage->getCompletionTokens());
        $this->assertEquals(239, $usage->getTotalTokens());
    }

    /**
     * @test
     */
    public function testNestedRunsDefaultToNone() {
        $response = new ChatResponse(new Message('assistant', 'hi'), 'm', new Usage(10, 5));

        $this->assertSame([], $response->getNestedRuns());
        $this->assertEquals(new Usage(10, 5), $response->getTotalUsage());
    }

    /**
     * @test
     */
    public function testTotalUsageAddsOwnUsageAndEveryNestedRun() {
        $runs = [
            new RunResult('a', 'm1', new Usage(100, 10, 40, 5), 2, [], 1),
            new RunResult('b', 'm2', new Usage(200, 20), 1, [], 1),
        ];
        $response = new ChatResponse(new Message('assistant', 'hi'), 'm', new Usage(1000, 100), 'stop', 'req', $runs);

        $total = $response->getTotalUsage();

        $this->assertSame($runs, $response->getNestedRuns());
        $this->assertSame(1300, $total->getPromptTokens());
        $this->assertSame(130, $total->getCompletionTokens());
        $this->assertSame(40, $total->getCachedTokens());
        $this->assertSame(5, $total->getCacheWriteTokens());
        $this->assertEquals(new Usage(1000, 100), $response->getUsage(), 'getUsage() stays the run\'s own usage');
    }

    /**
     * @test
     */
    public function testTotalUsageWorksWhenOnlyTheNestedRunsReportedUsage() {
        $response = new ChatResponse(new Message('assistant', 'hi'), 'm', null, null, null, [
            new RunResult('a', 'm1', new Usage(100, 10), 1, [], 1),
            new RunResult('b', 'm2', null, 1, [], 1),
        ]);

        $this->assertEquals(new Usage(100, 10), $response->getTotalUsage());
    }

    /**
     * @test
     */
    public function testTotalUsageIsNullWhenNothingReportedUsage() {
        $response = new ChatResponse(new Message('assistant', 'hi'), 'm', null, null, null, [
            new RunResult('a', 'm1', null, 1, [], 1),
        ]);

        $this->assertNull($response->getTotalUsage());
    }

    /**
     * @test
     */
    public function testNestedRunsSurviveToArrayAndFromArray() {
        $runs = [
            new RunResult('a', 'm1', new Usage(100, 10, 40, 5), 2, [['name' => 'lookup', 'ok' => true]], 12),
            new RunResult('b', 'm2', null, 1, [['name' => 'save', 'ok' => false]], 7),
        ];
        $response = new ChatResponse(new Message('assistant', 'hi'), 'm', new Usage(1000, 100), 'stop', 'req', $runs);

        $data = $response->toArray();
        $restored = ChatResponse::fromArray(json_decode(json_encode($data), true));

        $this->assertCount(2, $data['nested_runs']);
        $this->assertSame('a', $data['nested_runs'][0]['agent']);
        $this->assertEquals($runs, $restored->getNestedRuns());
        $this->assertEquals($response->getTotalUsage(), $restored->getTotalUsage());
    }

    /**
     * @test
     */
    public function testFromArrayWithoutNestedRunsKeyLoadsAsNone() {
        $data = (new ChatResponse(new Message('assistant', 'hi'), 'm'))->toArray();
        unset($data['nested_runs']);

        $this->assertSame([], ChatResponse::fromArray($data)->getNestedRuns());
    }

    /**
     * @test
     */
    public function testFromArrayIgnoresNestedRunEntriesThatAreNotArrays() {
        $data = (new ChatResponse(new Message('assistant', 'hi'), 'm'))->toArray();
        $data['nested_runs'] = ['junk', ['agent' => 'a']];

        $restored = ChatResponse::fromArray($data);

        $this->assertCount(1, $restored->getNestedRuns());
        $this->assertSame('a', $restored->getNestedRuns()[0]->getAgent());
    }

    /**
     * @test
     */
    public function testTotalCostAddsOwnCostAndNestedRunCosts() {
        $response = new ChatResponse(new Message('assistant', 'hi'), 'm', null, null, null, [
            new RunResult('a', 'm1', null, 1, [], 1, null, new CostResult(1.0, 0.5, 'm1')),
            new RunResult('b', 'm2', null, 1, [], 1, null, null),
        ]);
        $response->setCost(new CostResult(2.0, 1.0, 'm'));

        $total = $response->getTotalCost();

        $this->assertEqualsWithDelta(4.5, $total->getTotal(), 1e-9);
        $this->assertEqualsWithDelta(3.0, $response->getCost()->getTotal(), 1e-9, 'getCost() stays the run\'s own cost');
    }

    /**
     * @test
     */
    public function testTotalCostWorksWhenOnlyANestedRunHasACost() {
        $response = new ChatResponse(new Message('assistant', 'hi'), 'm', null, null, null, [
            new RunResult('a', 'm1', null, 1, [], 1, null, new CostResult(1.0, 0.5, 'm1')),
        ]);

        $this->assertEqualsWithDelta(1.5, $response->getTotalCost()->getTotal(), 1e-9);
    }

    /**
     * @test
     */
    public function testTotalCostIsNullWhenNoCostIsKnown() {
        $response = new ChatResponse(new Message('assistant', 'hi'), 'm', null, null, null, [
            new RunResult('a', 'm1', null, 1, [], 1),
        ]);

        $this->assertNull($response->getTotalCost());
    }

    /**
     * @test
     */
    public function testTotalCostIsNullWhenCurrenciesDiffer() {
        $response = new ChatResponse(new Message('assistant', 'hi'), 'm', null, null, null, [
            new RunResult('a', 'm1', null, 1, [], 1, null, new CostResult(1.0, 0.5, 'm1', 'EUR')),
        ]);
        $response->setCost(new CostResult(2.0, 1.0, 'm', 'USD'));

        $this->assertNull($response->getTotalCost());
        $this->assertNotNull($response->getNestedRuns()[0]->getCost(), 'each run keeps its own cost');
    }
}
