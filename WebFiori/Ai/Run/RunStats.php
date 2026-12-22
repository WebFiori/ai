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
     * Number of runs started so far per agent name.
     *
     * @var array<string, int>
     */
    private array $callsByAgent = [];

    /**
     * Source of the current time in seconds, on a monotonic clock.
     *
     * @var callable
     */
    private $clock;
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
     * The time of the clock when this state was created.
     *
     * @var float
     */
    private float $startedAt;

    /**
     * The time budget in seconds, or null for none.
     *
     * @var float|null
     */
    private ?float $timeLimit;

    /**
     * Whether the spent budget was already reported with an event.
     *
     * @var bool
     */
    private bool $timeLimitReported = false;

    /**
     * What the time budget covers.
     *
     * @var RunTimeScope
     */
    private RunTimeScope $timeScope;

    /**
     * Seconds the run had already worked when this clock started, for a resumed run.
     *
     * @var float
     */
    private float $timeUsedBefore;

    /**
     * Creates the shared state of a run tree.
     *
     * @param int|null $maxDepth The maximum nesting depth, or null for no limit.
     * @param int|null $maxAgentCalls The maximum number of agent runs, or null for no limit.
     * @param float|null $timeLimit The time budget in seconds, or null for none.
     * @param float $timeUsedBefore Seconds the run worked before this clock
     *        started, in the calls it was paused after. Always part of
     *        {@see getTimeUsed()}, and counted against the budget only in scope RUN.
     * @param callable|null $clock Returns the current time in seconds on a
     *        monotonic clock. Defaults to hrtime(); mainly for tests.
     * @param RunTimeScope $timeScope What the budget covers. Reported in events.
     */
    public function __construct(
        ?int $maxDepth = null,
        ?int $maxAgentCalls = null,
        ?float $timeLimit = null,
        float $timeUsedBefore = 0.0,
        ?callable $clock = null,
        RunTimeScope $timeScope = RunTimeScope::CALL
    ) {
        $this->timeScope = $timeScope;
        $this->maxDepth = $maxDepth;
        $this->maxAgentCalls = $maxAgentCalls;
        $this->timeLimit = $timeLimit;
        $this->timeUsedBefore = $timeUsedBefore;
        $this->clock = $clock ?? fn (): float => hrtime(true) / 1e9;
        $this->startedAt = ($this->clock)();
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
     * Returns the limit that a new nested run would exceed, if any.
     *
     * Checks the depth limit, then the time budget, then the limit of agent runs in
     * the tree, then the limit of runs of the given agent. A run that is not an
     * agent (no agent name) is checked against the depth limit and the time
     * budget only.
     *
     * @param int $depth The depth the new run would have.
     * @param string|null $agent The agent name of the new run, or null.
     * @param int|null $maxCallsOfAgent The maximum number of runs of that agent in
     *        the tree, or null for no limit.
     *
     * @return RunLimit|null The limit that would be exceeded, or null when the run may start.
     */
    public function findExceededLimit(int $depth, ?string $agent = null, ?int $maxCallsOfAgent = null): ?RunLimit {
        if ($this->maxDepth !== null && $depth > $this->maxDepth) {
            return new RunLimit(RunLimit::DEPTH, $this->maxDepth);
        }

        if ($this->isTimeSpent()) {
            return new RunLimit(RunLimit::TIME, $this->timeLimit);
        }

        if ($agent === null) {
            return null;
        }

        if ($this->maxAgentCalls !== null && $this->agentCalls >= $this->maxAgentCalls) {
            return new RunLimit(RunLimit::CALLS, $this->maxAgentCalls);
        }

        if ($maxCallsOfAgent !== null && $this->getAgentCallsOf($agent) >= $maxCallsOfAgent) {
            return new RunLimit(RunLimit::AGENT_CALLS, $maxCallsOfAgent);
        }

        return null;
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
     * Returns the number of runs of one agent started so far in the tree.
     *
     * @param string $agent The agent name.
     *
     * @return int The count.
     */
    public function getAgentCallsOf(string $agent): int {
        return $this->callsByAgent[$agent] ?? 0;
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
     * Returns the seconds left of the time budget.
     *
     * @return float|null The seconds, never below 0, or null without a budget.
     */
    public function getRemainingSeconds(): ?float {
        if ($this->timeLimit === null) {
            return null;
        }

        $counted = $this->timeScope === RunTimeScope::RUN
            ? $this->getTimeUsed()
            : ($this->clock)() - $this->startedAt;

        return max(0.0, $this->timeLimit - $counted);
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
     * Returns the time budget.
     *
     * @return float|null The seconds, or null for none.
     */
    public function getTimeLimit(): ?float {
        return $this->timeLimit;
    }

    /**
     * Returns what the time budget covers.
     *
     * @return RunTimeScope The scope.
     */
    public function getTimeScope(): RunTimeScope {
        return $this->timeScope;
    }

    /**
     * Returns the seconds the run has worked, in every scope: the time before this
     * clock started (a resumed run) plus the time since. A pause records it.
     *
     * @return float The seconds.
     */
    public function getTimeUsed(): float {
        return $this->timeUsedBefore + (($this->clock)() - $this->startedAt);
    }

    /**
     * Returns whether the time budget is spent.
     *
     * @return bool True when there is a budget and no time is left.
     */
    public function isTimeSpent(): bool {
        return $this->timeLimit !== null && $this->getRemainingSeconds() <= 0.0;
    }

    /**
     * Marks the spent budget as reported, so the event is emitted once per run tree.
     *
     * @return bool True the first time it is called, false after that.
     */
    public function markTimeLimitReported(): bool {
        $first = !$this->timeLimitReported;
        $this->timeLimitReported = true;

        return $first;
    }

    /**
     * Counts one more agent run in the tree.
     *
     * @param string $agent The name of the agent that runs.
     *
     * @return int The number of agent runs including this one.
     */
    public function recordAgentCall(string $agent): int {
        $this->callsByAgent[$agent] = $this->getAgentCallsOf($agent) + 1;

        return ++$this->agentCalls;
    }

    /**
     * Rebuilds the shared state of a run tree that paused, so its counters and
     * limits carry over to the resumed run.
     *
     * Values of the wrong type fall back to their defaults.
     *
     * @param array<string, mixed> $data The data of {@see toArray()}.
     * @param RunResult[] $results The results of the nested runs before the pause.
     * @param float|null $timeLimit The time budget of the resuming call, or null for none.
     * @param float $timeUsedBefore Seconds the run worked before it paused. Counted
     *        against the budget only in scope RUN.
     * @param callable|null $clock Returns the current time in seconds; mainly for tests.
     * @param RunTimeScope $timeScope What the budget covers.
     *
     * @return self The restored state.
     */
    public static function restore(array $data, array $results, ?float $timeLimit = null, float $timeUsedBefore = 0.0, ?callable $clock = null, RunTimeScope $timeScope = RunTimeScope::CALL): self {
        $limit = fn (string $key): ?int => is_int($data[$key] ?? null) ? $data[$key] : null;
        $stats = new self($limit('max_depth'), $limit('max_agent_calls'), $timeLimit, $timeUsedBefore, $clock, $timeScope);
        $stats->agentCalls = is_int($data['agent_calls'] ?? null) ? $data['agent_calls'] : 0;

        foreach (is_array($data['calls_by_agent'] ?? null) ? $data['calls_by_agent'] : [] as $agent => $count) {
            if (is_string($agent) && is_int($count)) {
                $stats->callsByAgent[$agent] = $count;
            }
        }

        foreach ($results as $result) {
            $stats->addResult($result);
        }

        return $stats;
    }

    /**
     * Returns the counters and limits as plain data, for a paused run.
     *
     * The results are not included: a paused run keeps them on its own.
     *
     * @return array{agent_calls: int, calls_by_agent: array<string, int>, max_depth: int|null, max_agent_calls: int|null} The data.
     */
    public function toArray(): array {
        return [
            'agent_calls' => $this->agentCalls,
            'calls_by_agent' => $this->callsByAgent,
            'max_depth' => $this->maxDepth,
            'max_agent_calls' => $this->maxAgentCalls,
        ];
    }
}
