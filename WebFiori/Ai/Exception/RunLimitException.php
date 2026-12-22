<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai\Exception;

/**
 * Thrown when a nested run would exceed a limit of its run tree.
 *
 * The limits are {@see \WebFiori\Ai\ChatOption::MAX_AGENT_DEPTH},
 * {@see \WebFiori\Ai\ChatOption::MAX_AGENT_CALLS} and
 * {@see \WebFiori\Ai\ChatOption::RUN_TIME_LIMIT}, set by the top-level run. An
 * `AgentTool` does not throw it: it returns an error result to the model
 * instead. It is thrown by `chat()` and `streamChat()` when they are given a
 * nested run context that is deeper than the limit, for example by a tool
 * handler that calls `chat()` itself.
 *
 * @author Ibrahim
 */
class RunLimitException extends AiException {
    /**
     * The limit that was reached: 'depth', 'calls', 'agent_calls' or 'time'.
     *
     * @var string
     */
    private string $limit;
    /**
     * The configured maximum.
     *
     * @var int|float
     */
    private int|float $max;

    /**
     * Creates a new RunLimitException instance.
     *
     * @param string $limit The limit that was reached: 'depth', 'calls', 'agent_calls' or 'time'.
     * @param int|float $max The configured maximum. Seconds for the time limit.
     * @param string $message A description of the limit.
     */
    public function __construct(string $limit, int|float $max, string $message) {
        parent::__construct($message);
        $this->limit = $limit;
        $this->max = $max;
    }

    /**
     * Returns the limit that was reached.
     *
     * @return string 'depth', 'calls', 'agent_calls' or 'time'.
     */
    public function getLimit(): string {
        return $this->limit;
    }

    /**
     * Returns the configured maximum.
     *
     * @return int|float The maximum.
     */
    public function getMax(): int|float {
        return $this->max;
    }
}
