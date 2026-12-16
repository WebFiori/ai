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
     * Run time in milliseconds.
     *
     * @var int
     */
    private int $durationMs;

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
     */
    public function __construct(
        string $agent,
        string $model,
        ?Usage $usage,
        int $requestCount,
        array $toolCalls,
        int $durationMs
    ) {
        $this->agent = $agent;
        $this->model = $model;
        $this->usage = $usage;
        $this->requestCount = $requestCount;
        $this->toolCalls = $toolCalls;
        $this->durationMs = $durationMs;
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
            (int) ($data['duration_ms'] ?? 0)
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
     * Returns the run time in milliseconds.
     *
     * @return int The duration.
     */
    public function getDurationMs(): int {
        return $this->durationMs;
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
        ];
    }
}
