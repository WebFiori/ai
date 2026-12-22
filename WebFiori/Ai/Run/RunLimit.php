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

use WebFiori\Ai\Exception\RunLimitException;

/**
 * A limit of a run tree that a new nested run would exceed. See ADR-0064.
 *
 * @author Ibrahim
 */
final class RunLimit {
    /**
     * The number of runs of one agent in the tree (`AgentTool` `maxCallsPerRun`).
     */
    public const AGENT_CALLS = 'agent_calls';
    /**
     * The number of agent runs in the tree ({@see \WebFiori\Ai\ChatOption::MAX_AGENT_CALLS}).
     */
    public const CALLS = 'calls';
    /**
     * The nesting depth ({@see \WebFiori\Ai\ChatOption::MAX_AGENT_DEPTH}).
     */
    public const DEPTH = 'depth';
    /**
     * The time budget of the run ({@see \WebFiori\Ai\ChatOption::RUN_TIME_LIMIT}), in seconds.
     */
    public const TIME = 'time';

    /**
     * Which limit: one of the constants of this class.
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
     * Creates a limit.
     *
     * @param string $limit One of the constants of this class.
     * @param int|float $max The configured maximum. Seconds for the time limit.
     */
    public function __construct(string $limit, int|float $max) {
        $this->limit = $limit;
        $this->max = $max;
    }

    /**
     * Returns which limit this is.
     *
     * @return string One of the constants of this class.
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

    /**
     * Returns a sentence that tells the model which limit was reached.
     *
     * @param string|null $agent The agent that was not run, or null for a nested
     *        run that is not an agent.
     *
     * @return string The message.
     */
    public function message(?string $agent = null): string {
        $subject = $agent === null ? 'The nested run' : 'Agent "'.$agent.'"';

        return match ($this->limit) {
            self::DEPTH => $subject.' was not run: agents may nest at most '.$this->max.' level(s) deep. Answer with the information you have.',
            self::CALLS => $subject.' was not run: at most '.$this->max.' agent call(s) are allowed in one request. Answer with the information you have.',
            self::TIME => $subject.' was not run: the time limit of '.$this->max.' second(s) was reached. Answer with the information you have.',
            default => $subject.' was not run: it may be called at most '.$this->max.' time(s) in one request. Answer with the information you have.',
        };
    }

    /**
     * Returns an exception that reports this limit.
     *
     * @param string|null $agent The agent that was not run, or null.
     *
     * @return RunLimitException The exception.
     */
    public function toException(?string $agent = null): RunLimitException {
        return new RunLimitException($this->limit, $this->max, $this->message($agent));
    }
}
