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

use WebFiori\Ai\Cancellation\CancellationToken;
use WebFiori\Ai\StatusEmitterInterface;

/**
 * Immutable description of one `chat()` or `streamChat()` run.
 *
 * The tool loop creates it and hands it to tools that implement
 * {@see \WebFiori\Ai\Tool\RunAwareToolInterface}. A tool that starts a nested run
 * derives a child with {@see child()} and passes it through
 * {@see \WebFiori\Ai\ChatOption::RUN_CONTEXT}. Nothing is stored on tools, so one
 * tool instance can run inside itself. See ADR-0064.
 *
 * @author Ibrahim
 */
final class RunContext {
    /**
     * Name of the agent of this run, or null at the top level.
     *
     * @var string|null
     */
    private ?string $agent;
    /**
     * Cancellation token of the whole run tree.
     *
     * @var CancellationToken|null
     */
    private ?CancellationToken $cancellationToken;

    /**
     * Nesting depth. 0 is the top-level run.
     *
     * @var int
     */
    private int $depth;

    /**
     * Where the events of the whole run tree go, or null when there is none.
     *
     * @var StatusEmitterInterface|null
     */
    private ?StatusEmitterInterface $eventSink;

    /**
     * Id of the run that started this one.
     *
     * @var string|null
     */
    private ?string $parentRunId;

    /**
     * Id of the tool call in the parent run that started this run.
     *
     * @var string|null
     */
    private ?string $parentToolCallId;

    /**
     * Unique id of this run.
     *
     * @var string
     */
    private string $runId;

    /**
     * State shared by the whole run tree.
     *
     * @var RunStats
     */
    private RunStats $stats;

    /**
     * Id of the tool call being executed in this run, if any.
     *
     * @var string|null
     */
    private ?string $toolCallId;

    /**
     * What this run did: requests sent and tools called.
     *
     * @var RunTrace
     */
    private RunTrace $trace;

    /**
     * Use {@see root()} or {@see child()} to create a context.
     */
    private function __construct(
        string $runId,
        int $depth,
        ?string $agent,
        ?string $parentRunId,
        ?string $parentToolCallId,
        ?string $toolCallId,
        ?CancellationToken $cancellationToken,
        RunStats $stats,
        RunTrace $trace,
        ?StatusEmitterInterface $eventSink
    ) {
        $this->runId = $runId;
        $this->depth = $depth;
        $this->agent = $agent;
        $this->parentRunId = $parentRunId;
        $this->parentToolCallId = $parentToolCallId;
        $this->toolCallId = $toolCallId;
        $this->cancellationToken = $cancellationToken;
        $this->stats = $stats;
        $this->trace = $trace;
        $this->eventSink = $eventSink;
    }

    /**
     * Derives the context of a nested run started by the tool call this context is
     * currently executing (see {@see withToolCall()}).
     *
     * The child is one level deeper, has a new run id and shares the cancellation
     * token and {@see RunStats} of this context. With an agent name it also counts
     * as an agent call. Without one it only adds depth.
     *
     * @param string|null $agent The agent name, or null for a nested run that is not an agent.
     *
     * @return self The child context.
     */
    public function child(?string $agent = null): self {
        if ($agent !== null) {
            $this->stats->recordAgentCall($agent);
        }

        return new self(
            self::newRunId(),
            $this->depth + 1,
            $agent,
            $this->runId,
            $this->toolCallId,
            null,
            $this->cancellationToken,
            $this->stats,
            new RunTrace(),
            $this->eventSink
        );
    }

    /**
     * Sends a status event of this run to the emitter of the run tree.
     *
     * The event is tagged with {@see tag()}. Nothing happens when the tree has no
     * emitter.
     *
     * @param string $status A {@see \WebFiori\Ai\Status} constant.
     * @param array<string, mixed> $context The event data.
     */
    public function emit(string $status, array $context = []): void {
        $this->eventSink?->emit($status, $this->tag($context));
    }

    /**
     * Returns the agent name of this run.
     *
     * @return string|null The name, or null at the top level and for nested runs that are not agents.
     */
    public function getAgent(): ?string {
        return $this->agent;
    }

    /**
     * Returns the cancellation token of the run tree.
     *
     * @return CancellationToken|null The token, or null when none was given.
     */
    public function getCancellationToken(): ?CancellationToken {
        return $this->cancellationToken;
    }

    /**
     * Returns the nesting depth. 0 is the top-level run.
     *
     * @return int The depth.
     */
    public function getDepth(): int {
        return $this->depth;
    }

    /**
     * Returns the emitter that receives the events of the whole run tree.
     *
     * @return StatusEmitterInterface|null The emitter, or null when there is none.
     */
    public function getEventSink(): ?StatusEmitterInterface {
        return $this->eventSink;
    }

    /**
     * Returns the id of the run that started this one.
     *
     * @return string|null The id, or null at the top level.
     */
    public function getParentRunId(): ?string {
        return $this->parentRunId;
    }

    /**
     * Returns the id of the tool call in the parent run that started this run.
     *
     * @return string|null The id, or null at the top level.
     */
    public function getParentToolCallId(): ?string {
        return $this->parentToolCallId;
    }

    /**
     * Returns the seconds left of the time budget of the run tree.
     *
     * A tool that starts its own `chat()` can use it to choose a request timeout
     * under the budget. The library does not change any timeout with it.
     *
     * @return float|null The seconds, never below 0, or null without a budget.
     */
    public function getRemainingSeconds(): ?float {
        return $this->stats->getRemainingSeconds();
    }

    /**
     * Returns the unique id of this run.
     *
     * @return string The id.
     */
    public function getRunId(): string {
        return $this->runId;
    }

    /**
     * Returns the state shared by the whole run tree.
     *
     * @return RunStats The shared state.
     */
    public function getStats(): RunStats {
        return $this->stats;
    }

    /**
     * Returns the id of the tool call being executed in this run.
     *
     * @return string|null The id, or null when no tool call is being executed.
     */
    public function getToolCallId(): ?string {
        return $this->toolCallId;
    }

    /**
     * Returns what this run did: the requests it sent and the tools it called.
     *
     * Every run has its own trace. Copies made with {@see withToolCall()} share it,
     * because they are the same run.
     *
     * @return RunTrace The trace of this run.
     */
    public function getTrace(): RunTrace {
        return $this->trace;
    }

    /**
     * Creates the context of a top-level run.
     *
     * @param CancellationToken|null $cancellationToken The token of the run tree.
     * @param RunStats|null $stats The shared state. A new one is created when null.
     * @param StatusEmitterInterface|null $eventSink The emitter that receives the
     *        events of the whole run tree. The client of the top-level run passes
     *        its own emitter.
     *
     * @return self The context, at depth 0.
     */
    public static function root(
        ?CancellationToken $cancellationToken = null,
        ?RunStats $stats = null,
        ?StatusEmitterInterface $eventSink = null
    ): self {
        return new self(self::newRunId(), 0, null, null, null, null, $cancellationToken, $stats ?? new RunStats(), new RunTrace(), $eventSink);
    }

    /**
     * Adds the keys that identify this run to the data of a status event.
     *
     * Every event gets `run_id`. Events of a nested run also get `depth` and
     * `parent_tool_call_id`, and `agent` when the run is an agent, so a consumer
     * can tell them from the events of the top-level run. A key that the event
     * already has is kept, so an event can name another agent than the run that
     * emits it, as {@see \WebFiori\Ai\Status::AGENT_STARTED} does.
     *
     * @param array<string, mixed> $context The event data.
     *
     * @return array<string, mixed> The data with the run keys added.
     */
    public function tag(array $context): array {
        $tags = ['run_id' => $this->runId];

        if ($this->depth > 0) {
            $tags['depth'] = $this->depth;
            $tags['parent_tool_call_id'] = $this->parentToolCallId;

            if ($this->agent !== null) {
                $tags['agent'] = $this->agent;
            }
        }

        return $context + $tags;
    }

    /**
     * Returns a copy of this context for the execution of one tool call.
     *
     * The copy has the same run id. Nested runs derived from it record the id as
     * their parent tool call.
     *
     * @param string $toolCallId The id of the tool call being executed.
     *
     * @return self The copy.
     */
    public function withToolCall(string $toolCallId): self {
        return new self(
            $this->runId,
            $this->depth,
            $this->agent,
            $this->parentRunId,
            $this->parentToolCallId,
            $toolCallId,
            $this->cancellationToken,
            $this->stats,
            $this->trace,
            $this->eventSink
        );
    }

    /**
     * Creates a unique run id.
     *
     * @return string A 16 character hexadecimal id.
     */
    private static function newRunId(): string {
        return bin2hex(random_bytes(8));
    }
}
