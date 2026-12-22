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

use WebFiori\Ai\Run\PausedRun;
use WebFiori\Ai\Run\RunResult;

/**
 * Represents a chat completion response from an AI provider.
 *
 * Contains the AI-generated message, token usage information,
 * the model that generated the response, and the reason generation stopped.
 *
 * @author Ibrahim
 */
class ChatResponse {
    /**
     * Finish reason of a response whose text is the final result of a tool.
     *
     * The tool loop ended because every tool call of an iteration returned a final
     * result ({@see \WebFiori\Ai\Tool\ToolResponse::final()}), so no further
     * request was sent to the model.
     */
    public const FINISH_TOOL_FINAL = 'tool_final';

    /**
     * Finish reason of a response whose run paused because a tool asked the user
     * a question. See {@see getPausedRun()}.
     */
    public const FINISH_PAUSED = 'paused';

    /**
     * Finish reason of a response written after the time budget of the run was
     * spent (ChatOption::RUN_TIME_LIMIT, ADR-0067): tool calls were skipped, and
     * the answer is the model's final request without tools, or the text so far.
     */
    public const FINISH_TIME_LIMIT = 'time_limit';
    /**
     * The cost of this request, if pricing is configured.
     *
     * @var CostResult|null
     */
    private ?CostResult $cost = null;
    /**
     * The reason the AI stopped generating.
     *
     * @var string|null
     */
    private ?string $finishReason;

    /**
     * The AI-generated response message.
     *
     * @var Message
     */
    private Message $message;

    /**
     * The model identifier that generated this response.
     *
     * @var string
     */
    private string $model;

    /**
     * Unique identifier for the request that produced this response.
     *
     * @var string|null
     */
    private ?string $requestId;

    /**
     * Token usage information for this response.
     *
     * @var Usage|null
     */
    private ?Usage $usage;

    /**
     * Results of the nested agent runs started during this response's run.
     *
     * @var RunResult[]
     */
    private array $nestedRuns;

    /**
     * The state of the paused run, when a tool asked the user a question.
     *
     * @var PausedRun|null
     */
    private ?PausedRun $pausedRun;

    /**
     * Creates a new ChatResponse instance.
     *
     * @param Message $message The AI-generated message.
     * @param string $model The model identifier that generated this response.
     * @param Usage|null $usage Token usage information, or null if not available.
     * @param string|null $finishReason The reason generation stopped.
     * @param string|null $requestId Unique request identifier for tracing.
     * @param RunResult[] $nestedRuns Results of the nested agent runs started
     *        during the run that produced this response.
     * @param PausedRun|null $pausedRun The state of the run when it paused for
     *        user input, or null.
     */
    public function __construct(
        Message $message,
        string $model,
        ?Usage $usage = null,
        ?string $finishReason = null,
        ?string $requestId = null,
        array $nestedRuns = [],
        ?PausedRun $pausedRun = null
    ) {
        $this->message = $message;
        $this->model = $model;
        $this->usage = $usage;
        $this->finishReason = $finishReason;
        $this->requestId = $requestId;
        $this->nestedRuns = $nestedRuns;
        $this->pausedRun = $pausedRun;
    }

    /**
     * Reconstructs a ChatResponse from its array representation.
     *
     * Note: cost is intentionally not restored — it is recomputed on demand
     * (e.g. on a cache miss) rather than persisted.
     *
     * @param array<string, mixed> $data The serialized response data.
     *
     * @return self The reconstructed response.
     */
    public static function fromArray(array $data): self {
        return new self(
            Message::fromArray($data['message'] ?? []),
            (string) ($data['model'] ?? ''),
            isset($data['usage']) && is_array($data['usage']) ? Usage::fromArray($data['usage']) : null,
            $data['finish_reason'] ?? null,
            $data['request_id'] ?? null,
            array_map(
                fn (array $run): RunResult => RunResult::fromArray($run),
                array_values(array_filter($data['nested_runs'] ?? [], 'is_array'))
            ),
            is_array($data['paused_run'] ?? null) ? PausedRun::fromArray($data['paused_run']) : null
        );
    }

    /**
     * Returns the cost of this request.
     *
     * Only available when a PricingConfig is configured on the provider.
     *
     * @return CostResult|null The cost result, or null if pricing is not configured.
     */
    public function getCost(): ?CostResult {
        return $this->cost;
    }

    /**
     * Returns the state of the run when it paused for user input.
     *
     * Store {@see PausedRun::toArray()} and resume with the user's answers. See ADR-0066.
     *
     * @return PausedRun|null The state, or null when the run did not pause.
     */
    public function getPausedRun(): ?PausedRun {
        return $this->pausedRun;
    }

    /**
     * Returns the reason the AI stopped generating.
     *
     * @return string|null The finish reason, or null if not available.
     */
    public function getFinishReason(): ?string {
        return $this->finishReason;
    }

    /**
     * Returns the AI-generated response message.
     *
     * @return Message The response message with role 'assistant'.
     */
    public function getMessage(): Message {
        return $this->message;
    }

    /**
     * Returns the model identifier that generated this response.
     *
     * @return string The model name (e.g., 'gpt-4o', 'gemini-1.5-pro').
     */
    public function getModel(): string {
        return $this->model;
    }

    /**
     * Returns the unique request identifier for tracing and correlation.
     *
     * Use this to correlate the response with metrics events emitted
     * during the request lifecycle.
     *
     * @return string|null The request ID, or null if not set.
     */
    public function getRequestId(): ?string {
        return $this->requestId;
    }

    /**
     * Returns the results of the nested agent runs started during this run.
     *
     * Only the top-level run reports them. A response produced by a nested run
     * has none, because its results belong to the run that started it. The list is
     * flat, in the order the nested runs finished, and includes runs nested more
     * than one level deep.
     *
     * @return RunResult[] The results, or an empty array when no agent ran.
     */
    public function getNestedRuns(): array {
        return $this->nestedRuns;
    }

    /**
     * Returns the total cost of the whole run: this response's own cost plus the
     * cost of every nested agent run.
     *
     * {@see getCost()} covers only the requests of this run. Each nested run is
     * priced by the provider that ran it.
     *
     * @return CostResult|null The total, or null when no cost is known, or when the
     *         costs are in different currencies and cannot be added. The cost of
     *         each nested run is still available from {@see getNestedRuns()}.
     */
    public function getTotalCost(): ?CostResult {
        $costs = [$this->cost, ...array_map(fn (RunResult $run): ?CostResult => $run->getCost(), $this->nestedRuns)];
        $currencies = array_unique(array_map(fn (CostResult $c): string => $c->getCurrency(), array_filter($costs)));

        if (count($currencies) > 1) {
            return null;
        }

        return CostResult::sum($costs);
    }

    /**
     * Returns the total usage of the whole run: this response's own requests plus
     * every nested agent run.
     *
     * {@see getUsage()} covers only the requests of this run. Each nested run's
     * usage covers only its own requests, so nothing is counted twice.
     *
     * @return Usage|null The total, or null when no request reported usage.
     */
    public function getTotalUsage(): ?Usage {
        return Usage::sum([
            $this->usage,
            ...array_map(fn (RunResult $run): ?Usage => $run->getUsage(), $this->nestedRuns),
        ]);
    }

    /**
     * Returns the token usage information for this response.
     *
     * When the call ran an auto-executed tool loop, this is the total over
     * every request the loop sent, including the final synthesis pass, not
     * only the last request.
     *
     * @return Usage|null The usage data, or null if not reported by the provider.
     */
    public function getUsage(): ?Usage {
        return $this->usage;
    }

    /**
     * Returns whether the run paused because a tool asked the user a question.
     *
     * @return bool True when {@see getPausedRun()} has a state.
     */
    public function isPaused(): bool {
        return $this->pausedRun !== null;
    }

    /**
     * Checks if the response contains tool calls that need to be executed.
     *
     * @return bool True if the AI requested one or more tool invocations.
     */
    public function hasToolCalls(): bool {
        return $this->message->hasToolCalls();
    }

    /**
     * Sets the cost result for this response.
     *
     * Called internally by AbstractClient after cost calculation.
     *
     * @param CostResult|null $cost The cost result.
     */
    public function setCost(?CostResult $cost): void {
        $this->cost = $cost;
    }

    /**
     * Exports the response to a JSON-safe associative array.
     *
     * The composed cost is intentionally excluded — it is recomputed rather
     * than persisted (see {@see getCost()}).
     *
     * @return array<string, mixed> The serialized response.
     */
    public function toArray(): array {
        return [
            'message' => $this->message->toArray(),
            'model' => $this->model,
            'usage' => $this->usage !== null ? $this->usage->toArray() : null,
            'finish_reason' => $this->finishReason,
            'request_id' => $this->requestId,
            'nested_runs' => array_map(fn (RunResult $run): array => $run->toArray(), $this->nestedRuns),
            'paused_run' => $this->pausedRun?->toArray(),
        ];
    }
}
