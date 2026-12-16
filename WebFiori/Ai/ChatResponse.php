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
 * Represents a chat completion response from an AI provider.
 *
 * Contains the AI-generated message, token usage information,
 * the model that generated the response, and the reason generation stopped.
 *
 * @author Ibrahim
 */
class ChatResponse {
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
     * Creates a new ChatResponse instance.
     *
     * @param Message $message The AI-generated message.
     * @param string $model The model identifier that generated this response.
     * @param Usage|null $usage Token usage information, or null if not available.
     * @param string|null $finishReason The reason generation stopped.
     * @param string|null $requestId Unique request identifier for tracing.
     */
    public function __construct(
        Message $message,
        string $model,
        ?Usage $usage = null,
        ?string $finishReason = null,
        ?string $requestId = null
    ) {
        $this->message = $message;
        $this->model = $model;
        $this->usage = $usage;
        $this->finishReason = $finishReason;
        $this->requestId = $requestId;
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
            $data['request_id'] ?? null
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
        ];
    }
}
