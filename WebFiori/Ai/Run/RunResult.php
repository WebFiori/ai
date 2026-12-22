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

use WebFiori\Ai\CostResult;
use WebFiori\Ai\Usage;

/**
 * The outcome of one nested run, as reported to the top-level run.
 *
 * It is a plain value object so it can be cached and serialized together with
 * a `ChatResponse`. See ADR-0064.
 *
 * @author Ibrahim
 */
class RunResult {
    /**
     * Name of the agent that ran.
     *
     * @var string
     */
    private string $agent;
    /**
     * Cost of the run, or null when pricing is not configured.
     *
     * @var CostResult|null
     */
    private ?CostResult $cost;
    /**
     * Run time in milliseconds.
     *
     * @var int
     */
    private int $durationMs;
    /**
     * Message of the error that ended the run, or null when it finished normally.
     *
     * @var string|null
     */
    private ?string $error;

    /**
     * Model that answered.
     *
     * @var string
     */
    private string $model;

    /**
     * Number of provider requests the run sent.
     *
     * @var int
     */
    private int $requestCount;

    /**
     * Whether the run stopped because the time budget was spent.
     *
     * @var bool
     */
    private bool $timeLimited;

    /**
     * Tools the run called, each as an array with 'name' and 'ok'.
     *
     * @var array<int, array{name: string, ok: bool}>
     */
    private array $toolCalls;

    /**
     * Total usage of the run, or null when the provider reported none.
     *
     * @var Usage|null
     */
    private ?Usage $usage;

    /**
     * Creates a result.
     *
     * @param string $agent The agent name.
     * @param string $model The model that answered.
     * @param Usage|null $usage The total usage of the run.
     * @param int $requestCount The number of provider requests sent.
     * @param array<int, array{name: string, ok: bool}> $toolCalls The tools called.
     * @param int $durationMs The run time in milliseconds.
     * @param string|null $error The message of the error that ended the run, or
     *        null when it finished normally. A failed run still reports the
     *        usage of the requests it sent before failing.
     * @param CostResult|null $cost The cost of the run in the currency of the
     *        provider that ran it, or null when pricing is not configured.
     * @param bool $timeLimited Whether the run stopped because the time budget
     *        (ChatOption::RUN_TIME_LIMIT) was spent, so its answer may be incomplete.
     */
    public function __construct(
        string $agent,
        string $model,
        ?Usage $usage,
        int $requestCount,
        array $toolCalls,
        int $durationMs,
        ?string $error = null,
        ?CostResult $cost = null,
        bool $timeLimited = false
    ) {
        $this->timeLimited = $timeLimited;
        $this->agent = $agent;
        $this->model = $model;
        $this->usage = $usage;
        $this->requestCount = $requestCount;
        $this->toolCalls = $toolCalls;
        $this->durationMs = $durationMs;
        $this->error = $error;
        $this->cost = $cost;
    }

    /**
     * Reconstructs a result from its array form.
     *
     * Missing keys fall back to empty values, so data written by an older
     * version still loads.
     *
     * @param array<string, mixed> $data The data from {@see toArray()}.
     *
     * @return self The result.
     */
    public static function fromArray(array $data): self {
        $toolCalls = [];

        foreach (($data['tool_calls'] ?? []) as $call) {
            $toolCalls[] = ['name' => (string) ($call['name'] ?? ''), 'ok' => (bool) ($call['ok'] ?? false)];
        }

        return new self(
            (string) ($data['agent'] ?? ''),
            (string) ($data['model'] ?? ''),
            isset($data['usage']) && is_array($data['usage']) ? Usage::fromArray($data['usage']) : null,
            (int) ($data['request_count'] ?? 0),
            $toolCalls,
            (int) ($data['duration_ms'] ?? 0),
            isset($data['error']) ? (string) $data['error'] : null,
            isset($data['cost']) && is_array($data['cost']) ? CostResult::fromArray($data['cost']) : null,
            (bool) ($data['time_limited'] ?? false)
        );
    }

    /**
     * Returns the agent name.
     *
     * @return string The name.
     */
    public function getAgent(): string {
        return $this->agent;
    }

    /**
     * Returns the cost of the run.
     *
     * @return CostResult|null The cost, or null when pricing is not configured.
     */
    public function getCost(): ?CostResult {
        return $this->cost;
    }

    /**
     * Returns the run time in milliseconds.
     *
     * @return int The duration.
     */
    public function getDurationMs(): int {
        return $this->durationMs;
    }

    /**
     * Returns the message of the error that ended the run.
     *
     * @return string|null The message, or null when the run finished normally.
     */
    public function getError(): ?string {
        return $this->error;
    }

    /**
     * Returns the model that answered.
     *
     * @return string The model.
     */
    public function getModel(): string {
        return $this->model;
    }

    /**
     * Returns the number of provider requests the run sent.
     *
     * @return int The count.
     */
    public function getRequestCount(): int {
        return $this->requestCount;
    }

    /**
     * Returns the tools the run called.
     *
     * @return array<int, array{name: string, ok: bool}> The calls.
     */
    public function getToolCalls(): array {
        return $this->toolCalls;
    }

    /**
     * Returns the total usage of the run.
     *
     * @return Usage|null The usage, or null when none was reported.
     */
    public function getUsage(): ?Usage {
        return $this->usage;
    }

    /**
     * Returns whether the run stopped because the time budget was spent.
     *
     * Its answer is the text the agent had, and may be incomplete.
     *
     * @return bool True when the run was cut short by the time budget.
     */
    public function isTimeLimited(): bool {
        return $this->timeLimited;
    }

    /**
     * Returns the array form of this result.
     *
     * @return array<string, mixed> The data.
     */
    public function toArray(): array {
        return [
            'agent' => $this->agent,
            'model' => $this->model,
            'usage' => $this->usage?->toArray(),
            'request_count' => $this->requestCount,
            'tool_calls' => $this->toolCalls,
            'duration_ms' => $this->durationMs,
            'error' => $this->error,
            'cost' => $this->cost?->toArray(),
            'time_limited' => $this->timeLimited,
        ];
    }
}
