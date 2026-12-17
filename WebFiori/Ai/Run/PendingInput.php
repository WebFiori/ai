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

use WebFiori\Ai\Exception\ResumeStateException;

/**
 * A question a tool asked the user, which a paused run waits for. See ADR-0066.
 *
 * @author Ibrahim
 */
final class PendingInput {
    /**
     * The arguments of the tool call that asked.
     *
     * @var array<string, mixed>
     */
    private array $arguments;
    /**
     * Allowed answers, for display. May be empty.
     *
     * @var string[]
     */
    private array $options;

    /**
     * The question.
     *
     * @var string
     */
    private string $question;

    /**
     * The name of the tool that asked.
     *
     * @var string
     */
    private string $tool;

    /**
     * The id of the tool call that asked.
     *
     * @var string
     */
    private string $toolCallId;

    /**
     * Creates a pending input.
     *
     * @param string $toolCallId The id of the tool call that asked.
     * @param string $tool The name of the tool that asked.
     * @param array<string, mixed> $arguments The arguments of that tool call.
     * @param string $question The question.
     * @param string[] $options Allowed answers, for display.
     */
    public function __construct(string $toolCallId, string $tool, array $arguments, string $question, array $options) {
        $this->toolCallId = $toolCallId;
        $this->tool = $tool;
        $this->arguments = $arguments;
        $this->question = $question;
        $this->options = array_values($options);
    }

    /**
     * Returns the result a tool call gets when its tool cannot handle the answer.
     *
     * Used for tools that do not implement
     * {@see \WebFiori\Ai\Tool\InputAwareToolInterface}: the model reads the
     * answer as the result of the call and decides what to do next.
     *
     * @param string $answer The user's answer.
     *
     * @return string The result text.
     */
    public static function defaultResult(string $answer): string {
        return 'The user answered: '.$answer;
    }

    /**
     * Reconstructs a pending input from its array form.
     *
     * @param array<string, mixed> $data The data from {@see toArray()}.
     *
     * @return self The pending input.
     *
     * @throws ResumeStateException If the data is not a pending input.
     */
    public static function fromArray(array $data): self {
        foreach (['tool_call_id', 'tool', 'question'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key]) || $data[$key] === '') {
                throw new ResumeStateException(ResumeStateException::REASON_INVALID_FORMAT, "A pending input has no valid '$key'.");
            }
        }

        if (!is_array($data['arguments'] ?? null) || !is_array($data['options'] ?? null)) {
            throw new ResumeStateException(ResumeStateException::REASON_INVALID_FORMAT, 'A pending input has no valid arguments or options.');
        }

        return new self($data['tool_call_id'], $data['tool'], $data['arguments'], $data['question'], $data['options']);
    }

    /**
     * Returns the arguments of the tool call that asked.
     *
     * @return array<string, mixed> The arguments.
     */
    public function getArguments(): array {
        return $this->arguments;
    }

    /**
     * Returns the allowed answers, for display.
     *
     * @return string[] The options, or an empty list.
     */
    public function getOptions(): array {
        return $this->options;
    }

    /**
     * Returns the question.
     *
     * @return string The question.
     */
    public function getQuestion(): string {
        return $this->question;
    }

    /**
     * Returns the name of the tool that asked.
     *
     * @return string The tool name.
     */
    public function getTool(): string {
        return $this->tool;
    }

    /**
     * Returns the id of the tool call that asked.
     *
     * @return string The tool call id.
     */
    public function getToolCallId(): string {
        return $this->toolCallId;
    }

    /**
     * Returns the array form of this pending input.
     *
     * @return array<string, mixed> The data.
     */
    public function toArray(): array {
        return [
            'tool_call_id' => $this->toolCallId,
            'tool' => $this->tool,
            'arguments' => $this->arguments,
            'question' => $this->question,
            'options' => $this->options,
        ];
    }
}
