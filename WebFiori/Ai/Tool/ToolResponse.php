<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai\Tool;

use WebFiori\Ai\ContentPart;

/**
 * Represents a rich tool output that can carry text and multimodal content.
 *
 * Tools currently return plain strings from `execute()`. `ToolResponse` allows
 * tools to optionally return structured content — text combined with images,
 * documents, or other content parts — so the model can visually analyze
 * extracted charts, diagrams, or other embedded media.
 *
 * Backward compatibility is preserved via `__toString()`: providers that do
 * not support multimodal tool results automatically receive only the text.
 * Existing tools returning plain strings are entirely unaffected.
 *
 * Usage:
 * ```php
 * // Text-only (same as returning a plain string)
 * return ToolResponse::text('The result is 42.');
 *
 * // Text + images (model can visually analyze the images)
 * return ToolResponse::withImages(
 *     'Extracted text from spreadsheet...',
 *     [
 *         ContentPart::imageBase64($base64Data, 'image/png'),
 *         ContentPart::imageBase64($chartData, 'image/png'),
 *     ]
 * );
 * ```
 *
 * @author Ibrahim
 */
class ToolResponse {
    /**
     * Allowed answers of an input request, for display.
     *
     * @var string[]
     */
    private array $inputOptions = [];
    /**
     * Whether this response represents a tool execution failure.
     *
     * @var bool
     */
    private bool $isError;
    /**
     * Whether this result is the final answer of the run.
     *
     * @var bool
     */
    private bool $isFinal;
    /**
     * The content parts carrying multimodal content.
     *
     * @var ContentPart[]
     */
    private array $parts;
    /**
     * The question of an input request, or null for any other response.
     *
     * @var string|null
     */
    private ?string $question = null;

    /**
     * The primary text content of the tool result.
     *
     * @var string
     */
    private string $text;

    /**
     * Creates a new ToolResponse instance.
     *
     * @param string $text The primary text content of the result.
     * @param ContentPart[] $parts Optional content parts (images, documents, etc.)
     *        for multimodal tool responses.
     * @param bool $isError Whether this response represents a tool failure.
     *        Defaults to false so existing usages remain successful results.
     * @param bool $isFinal Whether this result is the final answer of the run. An
     *        error result is never final.
     */
    public function __construct(string $text, array $parts = [], bool $isError = false, bool $isFinal = false) {
        $this->text = $text;
        $this->parts = $parts;
        $this->isError = $isError;
        $this->isFinal = $isFinal && !$isError;
    }

    /**
     * Returns the text content for backward-compatible string contexts.
     *
     * Providers that do not support multimodal tool results will use this
     * automatically when casting to string.
     *
     * @return string The text content.
     */
    public function __toString(): string {
        return $this->text;
    }

    /**
     * Creates a ToolResponse that represents a tool execution failure.
     *
     * Use this to signal failure deterministically so the status stream can
     * report the tool as failed ({@see \WebFiori\Ai\Status::TOOL_FAILED}) with
     * an `error_type` of `tool_error`. The message is still passed to the model
     * as the tool output so the conversation can continue.
     *
     * @param string $message A short description of what went wrong.
     * @param ContentPart[] $parts Optional content parts to accompany the error.
     *
     * @return self An error response.
     */
    public static function error(string $message, array $parts = []): self {
        return new self($message, $parts, true);
    }

    /**
     * Creates a ToolResponse whose text is the final answer of the run.
     *
     * When every tool call of one loop iteration returns a final result, the tool
     * loop ends without sending another request to the model. The text becomes the
     * content of the returned response (the texts of several final results are
     * joined with a blank line), and its finish reason is
     * {@see \WebFiori\Ai\ChatResponse::FINISH_TOOL_FINAL}. When only some
     * results of an iteration are final, the loop continues as usual and the text
     * is sent to the model like any other result.
     *
     * Content parts are kept for the model in that case, but only the text becomes
     * the final answer.
     *
     * @param string $text The final answer.
     * @param ContentPart[] $parts Optional content parts.
     *
     * @return self A final response.
     */
    public static function final(string $text, array $parts = []): self {
        return new self($text, $parts, false, true);
    }

    /**
     * Returns the allowed answers of an input request.
     *
     * @return string[] The options, or an empty list.
     */
    public function getInputOptions(): array {
        return $this->inputOptions;
    }

    /**
     * Returns the content parts carrying multimodal content.
     *
     * @return ContentPart[] The content parts, or empty array if text-only.
     */
    public function getParts(): array {
        return $this->parts;
    }

    /**
     * Returns the question of an input request.
     *
     * @return string|null The question, or null when this is not an input request.
     */
    public function getQuestion(): ?string {
        return $this->question;
    }

    /**
     * Returns the primary text content.
     *
     * @return string The text content.
     */
    public function getText(): string {
        return $this->text;
    }

    /**
     * Returns whether this response represents a tool execution failure.
     *
     * Tools may return `ToolResponse::error()` to signal a failure
     * deterministically, rather than relying on the older convention of
     * returning an error string. When true, the status stream reports the
     * tool as failed ({@see \WebFiori\Ai\Status::TOOL_FAILED}).
     *
     * @return bool True if this response is an error result.
     */
    public function isError(): bool {
        return $this->isError;
    }

    /**
     * Returns whether this result is the final answer of the run.
     *
     * @return bool True if created with {@see final()}.
     */
    public function isFinal(): bool {
        return $this->isFinal;
    }

    /**
     * Returns whether this response asks the user a question.
     *
     * @return bool True if created with {@see needsInput()}.
     */
    public function isInputRequest(): bool {
        return $this->question !== null;
    }

    /**
     * Returns whether this response carries multimodal content.
     *
     * @return bool True if there are content parts beyond plain text.
     */
    public function isMultimodal(): bool {
        return !empty($this->parts);
    }

    /**
     * Creates a ToolResponse that asks the user a question.
     *
     * The tool loop runs the other tool calls of the iteration, then pauses
     * without asking the model again. The response of the call is paused and
     * carries the state to resume it with the user's answer. A tool that has a
     * side effect asks before it acts, and acts in
     * {@see InputAwareToolInterface::executeWithAnswer()}. See ADR-0066.
     *
     * Only a top-level run pauses. Inside a nested agent run the call fails with
     * an error result instead (error type
     * {@see \WebFiori\Ai\Status::TOOL_ERROR_INPUT_NOT_SUPPORTED}), so the agent's
     * model can ask in its answer.
     *
     * @param string $question The question shown to the user.
     * @param string[] $options Allowed answers, for display. The library does not
     *        enforce them; a tool that needs a valid answer checks it.
     *
     * @return self An input request.
     *
     * @throws \InvalidArgumentException If the question is empty or the options
     *         are not a list of non-empty strings.
     */
    public static function needsInput(string $question, array $options = []): self {
        if (trim($question) === '') {
            throw new \InvalidArgumentException('needsInput() needs a question.');
        }

        if (!array_is_list($options)) {
            throw new \InvalidArgumentException('The options of needsInput() must be a list.');
        }

        foreach ($options as $option) {
            if (!is_string($option) || $option === '') {
                throw new \InvalidArgumentException('The options of needsInput() must be non-empty strings.');
            }
        }

        $response = new self($question);
        $response->question = $question;
        $response->inputOptions = $options;

        return $response;
    }

    /**
     * Creates a text-only ToolResponse.
     *
     * Equivalent to returning a plain string from a tool, but wrapped in
     * ToolResponse for consistency and forward compatibility.
     *
     * @param string $text The text result.
     *
     * @return self A text-only response.
     */
    public static function text(string $text): self {
        return new self($text);
    }

    /**
     * Creates a ToolResponse with text and image content parts.
     *
     * Allows a tool to return extracted images alongside text so the model
     * can visually analyze charts, diagrams, or other embedded media.
     *
     * @param string $text The text portion of the result.
     * @param ContentPart[] $images An array of ContentPart image objects.
     *
     * @return self A multimodal response with text and images.
     */
    public static function withImages(string $text, array $images): self {
        return new self($text, $images);
    }

    /**
     * Creates a ToolResponse with text and arbitrary content parts.
     *
     * For advanced use cases where the tool returns mixed content (text,
     * images, documents, etc.).
     *
     * @param string $text The text portion of the result.
     * @param ContentPart[] $parts An array of ContentPart objects.
     *
     * @return self A multimodal response.
     */
    public static function withParts(string $text, array $parts): self {
        return new self($text, $parts);
    }
}
