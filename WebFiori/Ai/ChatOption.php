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
 * Constants for chat request option keys.
 *
 * These are the recognized keys in the $options array passed to chat(),
 * streamChat(), and related methods. Using these constants instead of
 * raw strings provides IDE discoverability and prevents typo-related bugs.
 *
 * Usage:
 * ```php
 * $client->chat($messages, [
 *     ChatOption::TEMPERATURE => 0.7,
 *     ChatOption::MAX_TOKENS  => 1024,
 *     ChatOption::JSON_MODE   => true,
 * ]);
 * ```
 *
 * @author Ibrahim
 */
final class ChatOption {
    /**
     * Whether to automatically execute tool calls and feed results back.
     */
    public const AUTO_EXECUTE_TOOLS = 'auto_execute_tools';

    // ─── Cancellation ─────────────────────────────────────────────────────────

    /**
     * A CancellationToken used to abort an in-flight request.
     *
     * When present, the token is honored by the HTTP transport (socket
     * teardown) and the auto-execute tool loop. Non-streaming calls throw
     * OperationCancelledException on cancel; streaming calls invoke their
     * `onCancel` callback with the partial response.
     *
     * @see \WebFiori\Ai\Cancellation\CancellationToken
     */
    public const CANCELLATION_TOKEN = 'cancellation_token';

    /**
     * A callable invoked when a streaming request is cancelled.
     *
     * Receives the accumulated partial ChatResponse (text so far, token count,
     * model; tool calls best-effort). Only used by streamChat(): on cancel this
     * is called instead of onComplete, and cancellation is not surfaced through
     * onError. Signature: function(\WebFiori\Ai\ChatResponse $partial): void
     */
    public const ON_CANCEL = 'on_cancel';

    // ─── Embeddings ───────────────────────────────────────────────────────────

    /**
     * The number of dimensions for embedding vectors.
     */
    public const DIMENSIONS = 'dimensions';

    // ─── Guardrails ─────────────────────────────────────────────────────────

    /**
     * A DomainBoundaries instance used to short-circuit off-topic requests
     * before the provider is called. When the latest user message is out of
     * scope, chat() returns a synthetic ChatResponse without an HTTP call.
     */
    public const DOMAIN_BOUNDARIES = 'domain_boundaries';

    /**
     * The model to use specifically for embedding generation.
     */
    public const EMBEDDING_MODEL = 'embedding_model';

    // ─── Routing ──────────────────────────────────────────────────────────────

    /**
     * Forces routing to a specific provider/tier, bypassing strategy.
     */
    public const FORCE_PROVIDER = 'force_provider';

    // ─── Structured Output ────────────────────────────────────────────────────

    /**
     * When true, instructs the model to output valid JSON.
     */
    public const JSON_MODE = 'json_mode';

    /**
     * A JSON Schema that the model's output must conform to.
     */
    public const JSON_SCHEMA = 'json_schema';

    /**
     * The maximum number of agent runs in one request, across all nesting levels.
     *
     * Read only by the top-level run. When it is reached, an AgentTool does not
     * run its agent and returns an error result to the model instead, so the model
     * can answer with what it has. Off (null) by default. See ADR-0064.
     */
    public const MAX_AGENT_CALLS = 'max_agent_calls';

    /**
     * The maximum nesting depth of runs in one request.
     *
     * 1 allows agents called by the top-level run but no agent inside an agent;
     * 0 allows no nested run. Read only by the top-level run. An AgentTool that
     * would go deeper returns an error result to the model. A nested chat() that
     * a tool handler starts with a child context deeper than the limit throws a
     * RunLimitException. Off (null) by default. See ADR-0064.
     */
    public const MAX_AGENT_DEPTH = 'max_agent_depth';

    /**
     * Maximum number of tokens to generate in the response.
     */
    public const MAX_TOKENS = 'max_tokens';

    /**
     * When the auto-execute tool loop exits because it hit
     * {@see ChatOption::MAX_TOOL_ITERATIONS} while the model is still requesting
     * tool calls, issue one final request with tools removed so the model must
     * answer in text instead of returning unanswered tool calls.
     *
     * Boolean; defaults to false (no synthesis pass). See ADR-0059.
     */
    public const FINAL_SYNTHESIS_ON_MAX_ITERATIONS = 'final_synthesis_on_max_iterations';

    /**
     * Optional instruction injected on the final synthesis request triggered by
     * {@see ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS}. When null (default),
     * no prompt is injected — tools are simply removed and the conversation
     * resent. Has no effect unless the synthesis pass is enabled.
     *
     * Nullable string; defaults to null. See ADR-0059.
     */
    public const FINAL_SYNTHESIS_PROMPT = 'final_synthesis_prompt';

    /**
     * Maximum number of tool call/response iterations before stopping.
     */
    public const MAX_TOOL_ITERATIONS = 'max_tool_iterations';
    // ─── Core Parameters ──────────────────────────────────────────────────────

    /**
     * The model identifier to use for the request.
     */
    public const MODEL = 'model';

    /**
     * Whether to execute multiple tool calls in parallel.
     */
    public const PARALLEL_TOOL_EXECUTION = 'parallel_tool_execution';

    // ─── Google Interactions API ──────────────────────────────────────────────

    /**
     * The ID of a previous interaction for multi-turn conversations.
     */
    public const PREVIOUS_INTERACTION_ID = 'previous_interaction_id';

    // ─── Metadata ─────────────────────────────────────────────────────────────

    /**
     * A unique identifier for the request, used in logging and metrics.
     */
    public const REQUEST_ID = 'request_id';

    /**
     * The state of a paused run to resume (ADR-0066).
     *
     * A {@see \WebFiori\Ai\Run\PausedRun}, or the array of its toArray(). The
     * state carries the conversation, so the messages of the call must be empty.
     * Needs {@see RESUME_ANSWER}, {@see AUTO_EXECUTE_TOOLS} and the tools of the
     * paused run in {@see TOOLS}. `null` is a normal call, as if the option were
     * absent. Anything else is an InvalidConfigException.
     * {@see \WebFiori\Ai\Provider\AbstractClient::resume()} is the same call.
     */
    public const RESUME = 'resume';

    /**
     * The user's answer to a paused run (ADR-0066).
     *
     * A string when exactly one question is pending, or a map from tool call id to
     * answer. Only allowed together with {@see RESUME}.
     */
    public const RESUME_ANSWER = 'resume_answer';

    /**
     * The longest time, in seconds, between a pause and its resume (ADR-0066).
     *
     * A positive integer. An older state, or one created more than
     * {@see \WebFiori\Ai\Run\PausedRun::CLOCK_SKEW} seconds in the future, fails
     * with a ResumeStateException (`expired`). No limit when absent.
     */
    public const RESUME_MAX_AGE = 'resume_max_age';

    /**
     * The key that verifies the signature of a stored paused run (ADR-0066).
     *
     * A string of at least 32 bytes, or a list of them when keys rotate: any key
     * of the list verifies. An array in {@see RESUME} must have a signature that
     * matches. A {@see \WebFiori\Ai\Run\PausedRun} in RESUME must have been read
     * with a key. Sign with {@see \WebFiori\Ai\Run\PausedRun::toArray()}, which
     * takes the same value and signs with the first key. The library never reads
     * the key from the environment and never logs it.
     */
    public const RESUME_SIGNING_KEY = 'resume_signing_key';

    /**
     * Retry once without a sampling hint the model refused. Off by default.
     *
     * When true and a request fails with UnsupportedParameterException for one of
     * `temperature`, `top_p`, `top_k`, `frequency_penalty` or `presence_penalty`
     * that the call sent, the request is sent once more without it, and later
     * requests of the call (tool-loop iterations, the final synthesis) do not send
     * it either. For a conflict, only the last-named option is dropped. Other
     * options are never dropped. There is at most one retry per call, and it logs
     * a warning naming the model, the option, the reason and the value, so it can
     * be added to the client config's dropOptions. See ADR-0065.
     */
    public const RETRY_WITHOUT_REFUSED_HINTS = 'retry_without_refused_hints';

    /**
     * The RunContext of the run this call belongs to.
     *
     * Pass it to a nested chat() or streamChat() call that is started from a
     * tool, normally one derived with RunContext::child(), so the nested run is
     * attributed to its parent. When absent, the call is a top-level run and
     * creates its own root context. See ADR-0064.
     *
     * @see \WebFiori\Ai\Run\RunContext
     */
    public const RUN_CONTEXT = 'run_context';

    /**
     * The time budget of the run, in seconds (ADR-0067).
     *
     * A positive number, `0.5` included. Read only by the top-level run, which
     * shares it with its nested runs. The budget is soft: it is checked before
     * each request and each tool call, and nothing in flight is interrupted. Use
     * a CancellationToken to abort a request. Off when absent.
     */
    public const RUN_TIME_LIMIT = 'run_time_limit';

    /**
     * What {@see RUN_TIME_LIMIT} covers: a {@see \WebFiori\Ai\Run\RunTimeScope}.
     *
     * `CALL` (default) gives each call its own budget, so a resume starts a new
     * clock. `RUN` shares one budget across the pauses of a run. Needs
     * RUN_TIME_LIMIT.
     */
    public const RUN_TIME_SCOPE = 'run_time_scope';

    /**
     * Stop sequences that cause the model to stop generating.
     */
    public const STOP = 'stop';

    /**
     * Controls randomness of the response (0.0 = deterministic, 2.0 = most random).
     */
    public const TEMPERATURE = 'temperature';

    /**
     * A {@see Context\ToolLoopOverflowBehavior} controlling how
     * mid-loop overflow is handled when
     * {@see self::TRUNCATE_BETWEEN_TOOL_ITERATIONS} is enabled.
     *
     * Defaults to ToolLoopOverflowBehavior::DROP_OLDEST.
     */
    public const TOOL_LOOP_OVERFLOW_BEHAVIOR = 'tool_loop_overflow_behavior';

    /**
     * An optional {@see Provider\ProviderInterface} used to
     * summarize dropped tool-call groups when
     * {@see self::TOOL_LOOP_OVERFLOW_BEHAVIOR} is
     * ToolLoopOverflowBehavior::SUMMARIZE. Prefer a cheap/fast model.
     *
     * When not provided, a configured SummarizingWindowStrategy's summarizer is
     * reused; if neither is available, chat() fails fast with a configuration
     * error.
     */
    public const TOOL_LOOP_SUMMARIZER = 'tool_loop_summarizer';

    // ─── Tool Calling ─────────────────────────────────────────────────────────

    /**
     * Array of Tool/ToolInterface instances available for the model to call.
     */
    public const TOOLS = 'tools';

    /**
     * Nucleus sampling: only consider tokens with cumulative probability <= top_p.
     */
    public const TOP_P = 'top_p';

    /**
     * When true, re-applies the configured context window strategy *between*
     * tool-execution iterations (not just once before the loop), keeping the
     * accumulating conversation within budget during long tool chains.
     *
     * Opt-in; defaults to false. No-op when no context strategy is configured.
     * Truncation is tool-call-pair aware so outgoing requests stay valid.
     */
    public const TRUNCATE_BETWEEN_TOOL_ITERATIONS = 'truncate_between_tool_iterations';

    /**
     * Prevent instantiation.
     */
    private function __construct() {
    }
}
