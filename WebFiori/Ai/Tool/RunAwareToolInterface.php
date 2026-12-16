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
 * A tool that needs to know which run is calling it.
 *
 * The tool loop calls {@see executeInRun()} on tools that implement this
 * interface, and {@see ToolInterface::execute()} on all others. The context is an
 * argument of the call and is never stored on the tool, so the same instance can
 * run inside itself. Implement this only when the context is needed, for example
 * to start a nested run. Tools that wrap another tool should implement it and
 * forward the context when the wrapped tool implements it. See ADR-0064.
 *
 * @author Ibrahim
 */
interface RunAwareToolInterface extends ToolInterface {
    /**
     * Executes the tool as part of a run.
     *
     * @param array<string, mixed> $arguments The arguments provided by the AI model.
     * @param RunContext $run The run that called the tool. Its tool call id is the
     *        id of this call.
     *
     * @return string|ToolResponse The result of the tool execution.
     */
    public function executeInRun(array $arguments, RunContext $run): string|ToolResponse;
}
