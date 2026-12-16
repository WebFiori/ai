<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai\Run;

use WebFiori\Ai\Usage;

/**
 * What one run did: the requests it sent and the tools it called.
 *
 * Each run has its own trace, held by its {@see RunContext}. The tool loop fills
 * it in while the run executes, and whoever started a nested run reads it
 * afterwards to build a {@see RunResult}. See ADR-0064.
 *
 * @author Ibrahim
 */
class RunTrace {
    /**
     * Number of provider requests the run sent.
     *
     * @var int
     */
    private int $requestCount = 0;
    /**
     * Tools the run called, in call order.
     *
     * @var array<int, array{name: string, ok: bool}>
     */
    private array $toolCalls = [];
    /**
     * Usage reported by the requests of the run, in request order.
     *
     * @var array<int, Usage|null>
     */
    private array $usages = [];

    /**
     * Returns the number of provider requests the run sent.
     *
     * @return int The count.
     */
    public function getRequestCount(): int {
        return $this->requestCount;
    }

    /**
     * Returns the tools the run called, in call order.
     *
     * @return array<int, array{name: string, ok: bool}> The calls.
     */
    public function getToolCalls(): array {
        return $this->toolCalls;
    }

    /**
     * Returns the usage of all the requests the run sent that reported usage.
     *
     * Only requests whose usage was recorded with {@see recordUsage()} are
     * included, so this is what a run spent even when it ended with an error and
     * no response exists.
     *
     * @return Usage|null The summed usage, or null when no request reported any.
     */
    public function getUsage(): ?Usage {
        return Usage::sum($this->usages);
    }

    /**
     * Counts one more provider request.
     */
    public function recordRequest(): void {
        $this->requestCount++;
    }

    /**
     * Records a tool call and whether it succeeded.
     *
     * @param string $name The tool name.
     * @param bool $ok False when the tool was not found, threw, or returned an error response.
     */
    public function recordToolCall(string $name, bool $ok): void {
        $this->toolCalls[] = ['name' => $name, 'ok' => $ok];
    }

    /**
     * Records the usage a request reported.
     *
     * @param Usage|null $usage The usage of one response, or null when it reported none.
     */
    public function recordUsage(?Usage $usage): void {
        $this->usages[] = $usage;
    }
}
