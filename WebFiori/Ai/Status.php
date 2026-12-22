<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai;

/**
 * Status event constants for real-time progress tracking.
 *
 * These constants identify the current operation during a chat() call,
 * allowing frontend applications to show meaningful progress indicators.
 *
 * @author Ibrahim
 */
final class Status {
    // Agent runs started by an AgentTool. Emitted by the run that called the
    // agent, with `agent`, `tool_call_id` and, on completion, `duration_ms`, `ok`
    // and, on failure, `error`.
    public const AGENT_COMPLETED = 'agent_completed';
    public const AGENT_FAILED = 'agent_failed';
    // An agent was not run because a limit of the run tree was reached. Carries
    // `agent`, `tool_call_id`, `limit` (a RunLimit constant) and `max`.
    public const AGENT_LIMIT_REACHED = 'agent_limit_reached';
    public const AGENT_STARTED = 'agent_started';
    // Domain boundaries
    public const BOUNDARY_ALLOWED = 'boundary_allowed';
    public const BOUNDARY_REDIRECT = 'boundary_redirect';
    // Cache
    public const CACHE_HIT = 'cache_hit';
    public const CACHE_MISS = 'cache_miss';
    public const CANCELLED = 'cancelled';
    public const COMPLETED = 'completed';
    public const ERROR = 'error';
    // A tool asked the user a question and the run paused (ADR-0066). Carries
    // `pending_inputs`, a list of `tool_call_id`, `tool`, `question`, `options`.
    public const PAUSED = 'paused';
    // Request lifecycle
    public const PREPARING = 'preparing';
    // A paused run was resumed with the user's answers (ADR-0066). Carries
    // `paused_run_id` and `answered`, the tool call ids that got an answer.
    public const RESUMED = 'resumed';
    public const SENDING_REQUEST = 'sending_request';
    // Emitted before the final tools-off synthesis request issued when the tool
    // loop exits on its iteration cap with pending tool calls (ADR-0059).
    public const FINAL_SYNTHESIS = 'final_synthesis';

    // Tool execution
    // The time budget of the run (ChatOption::RUN_TIME_LIMIT) was found spent.
    // Emitted once per run tree, with `limit_seconds`, `used_seconds` and
    // `scope` ('call' or 'run'). ADR-0067.
    public const TIME_LIMIT_REACHED = 'time_limit_reached';
    public const TOOL_CALLING = 'tool_calling';
    public const TOOL_COMPLETED = 'tool_completed';
    // Allowed values for the `error_type` field on TOOL_FAILED (and on
    // TOOL_COMPLETED when `ok` is false). Consumers should compare against
    // these constants rather than hard-coding the raw strings:
    //   TOOL_ERROR_NOT_FOUND  → the requested tool was not registered.
    //   TOOL_ERROR_EXCEPTION  → the tool's execute() threw a Throwable.
    //   TOOL_ERROR_RETURNED   → the tool returned ToolResponse::error().
    //   TOOL_ERROR_INPUT_NOT_SUPPORTED → the tool asked the user a question
    //     (ToolResponse::needsInput()) inside a nested agent run, which cannot
    //     pause yet (ADR-0066).
    public const TOOL_ERROR_EXCEPTION = 'exception';
    public const TOOL_ERROR_INPUT_NOT_SUPPORTED = 'input_not_supported';
    public const TOOL_ERROR_NOT_FOUND = 'not_found';
    public const TOOL_ERROR_RETURNED = 'tool_error';
    // TOOL_ERROR_TIME_LIMIT → the time budget of the run was spent, so the call
    //     was not run (ChatOption::RUN_TIME_LIMIT, ADR-0067).
    public const TOOL_ERROR_TIME_LIMIT = 'time_limit';
    public const TOOL_EXECUTING = 'tool_executing';
    public const TOOL_FAILED = 'tool_failed';

    public const TRUNCATING_CONTEXT = 'truncating_context';
    public const WAITING_RESPONSE = 'waiting_response';
}
