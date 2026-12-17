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

use WebFiori\Ai\Run\RunContext;

/**
 * A tool that asks the user a question and handles the answer itself.
 *
 * The tool returns {@see ToolResponse::needsInput()} from `execute()`, and the
 * run pauses. When the run is resumed, the loop calls {@see executeWithAnswer()}
 * with the arguments of that tool call and the user's answer, and its return
 * value becomes the result of the call. A tool that does not implement this
 * interface gets the answer itself as its result.
 *
 * Use it for tools with a side effect: ask in `execute()`, act only in
 * `executeWithAnswer()`, so nothing happens before the user confirms, and the
 * action uses exactly the arguments the user saw. A tool that wraps another tool
 * should implement it and forward the call. See ADR-0066.
 *
 * @author Ibrahim
 */
interface InputAwareToolInterface extends ToolInterface {
    /**
     * Handles the user's answer to the question this tool asked.
     *
     * @param array<string, mixed> $arguments The arguments of the tool call that asked.
     * @param string $answer The user's answer.
     * @param RunContext $run The run that resumed. Its tool call id is the id of that call.
     *
     * @return string|ToolResponse The result of the call. Return
     *         {@see ToolResponse::needsInput()} to ask again.
     */
    public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse;
}
