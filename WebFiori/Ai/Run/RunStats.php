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

/**
 * Mutable state shared by every run of one run tree.
 *
 * A top-level `chat()` or `streamChat()` creates one instance. Each nested
 * run created through {@see RunContext::child()} receives the same instance, so
 * counters and collected results cover the whole tree. See ADR-0064.
 *
 * @author Ibrahim
 */
class RunStats {
    /**
     * Number of agent runs started so far in the tree.
     *
     * @var int
     */
    private int $agentCalls = 0;
    /**
     * Maximum number of agent runs allowed in the tree, or null for no limit.
     *
     * @var int|null
     */
    private ?int $maxAgentCalls;

    /**
     * Maximum nesting depth allowed in the tree, or null for no limit.
     *
     * @var int|null
     */
    private ?int $maxDepth;

    /**
     * Results of the nested runs, in the order they were added.
     *
     * @var RunResult[]
     */
    private array $results = [];

    /**
     * Creates the shared state of a run tree.
     *
     * @param int|null $maxDepth The maximum nesting depth, or null for no limit.
     * @param int|null $maxAgentCalls The maximum number of agent runs, or null for no limit.
     */
    public function __construct(?int $maxDepth = null, ?int $maxAgentCalls = null) {
        $this->maxDepth = $maxDepth;
        $this->maxAgentCalls = $maxAgentCalls;
    }

    /**
     * Adds the result of a finished nested run.
     *
     * @param RunResult $result The result to add.
     */
    public function addResult(RunResult $result): void {
        $this->results[] = $result;
    }

    /**
     * Returns the number of agent runs started so far in the tree.
     *
     * @return int The count.
     */
    public function getAgentCalls(): int {
        return $this->agentCalls;
    }

    /**
     * Returns the maximum number of agent runs allowed in the tree.
     *
     * @return int|null The limit, or null when there is none.
     */
    public function getMaxAgentCalls(): ?int {
        return $this->maxAgentCalls;
    }

    /**
     * Returns the maximum nesting depth allowed in the tree.
     *
     * @return int|null The limit, or null when there is none.
     */
    public function getMaxDepth(): ?int {
        return $this->maxDepth;
    }

    /**
     * Returns the results of the nested runs added so far.
     *
     * @return RunResult[] The results, in the order they were added.
     */
    public function getResults(): array {
        return $this->results;
    }

    /**
     * Counts one more agent run in the tree.
     *
     * @return int The number of agent runs including this one.
     */
    public function recordAgentCall(): int {
        return ++$this->agentCalls;
    }
}
