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

use WebFiori\Ai\Cancellation\CancellationToken;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\ProviderInterface;
use WebFiori\Ai\Role;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Status;

/**
 * A tool that delegates tasks to a sub-agent powered by an AI provider.
 *
 * AgentTool wraps an AI provider and an agent profile, allowing one AI
 * model to delegate work to another agent during tool execution. The
 * sub-agent operates with its own system prompt, tools, and conversation
 * strategy.
 *
 * @author Ibrahim
 */
class AgentTool implements RunAwareToolInterface {
    /**
     * Hook that runs after each run of the agent, whether it succeeded or failed.
     *
     * @var callable|null
     */
    private $afterRun = null;
    /**
     * Hook that runs before each run of the agent.
     *
     * @var callable|null
     */
    private $beforeRun = null;
    /**
     * Conversation messages used in FULL_HISTORY mode.
     *
     * @var Message[]
     */
    private array $conversationContext;
    /**
     * Cancellation token used when the tool is run through execute() instead of
     * the tool loop.
     *
     * @var CancellationToken|null
     */
    private ?CancellationToken $cancellationToken = null;

    /**
     * A description of what this agent tool does.
     *
     * @var string
     */
    private string $description;

    /**
     * Whether the sub-agent's answer is the final answer of the calling run.
     *
     * @var bool
     */
    private bool $finalAnswer;

    /**
     * Maximum number of runs of this agent in one request, or null for no limit.
     *
     * @var int|null
     */
    private ?int $maxCallsPerRun;

    /**
     * The agent's long-term memory for recall and remember operations.
     *
     * @var AgentMemory|null
     */
    private ?AgentMemory $memory;

    /**
     * The message strategy controlling how context is passed to the agent.
     *
     * @var AgentMessageStrategy
     */
    private AgentMessageStrategy $messageStrategy;

    /**
     * The unique name of this agent tool.
     *
     * @var string
     */
    private string $name;

    /**
     * Extra options passed to the agent's chat() call.
     *
     * @var array<string, mixed>
     */
    private array $options;

    /**
     * The agent profile defining identity, skills, and instructions.
     *
     * @var AgentProfile
     */
    private AgentProfile $profile;

    /**
     * The AI provider used by the sub-agent.
     *
     * @var ProviderInterface
     */
    private ProviderInterface $provider;

    /**
     * The strategy for extracting facts to remember from conversations.
     *
     * @var RememberStrategyInterface|null
     */
    private ?RememberStrategyInterface $rememberStrategy;

    /**
     * Resolves the tools of the sub-agent at call time, or null to use the profile's.
     *
     * @var callable|null
     */
    private $toolsResolver = null;

    /**
     * Creates a new AgentTool instance.
     *
     * @param string $name The unique name of this agent tool.
     * @param string $description A description of what this agent does,
     *        used by the parent model to decide when to invoke it.
     * @param ProviderInterface $provider The AI provider for the sub-agent.
     * @param AgentProfile|string $profile The agent profile or a plain system
     *        prompt string (which will be wrapped in a minimal profile).
     * @param AgentMessageStrategy $messageStrategy Controls how messages are
     *        passed to the sub-agent.
     * @param array<string, mixed> $options Extra options for the agent's chat() call.
     * @param AgentMemory|null $memory Optional long-term memory for recall/remember.
     * @param RememberStrategyInterface|null $rememberStrategy Optional strategy for extracting facts to remember.
     * @param int|null $maxCallsPerRun The maximum number of times this agent may run
     *        in one request, across all nesting levels, or null for no limit. It is
     *        checked in addition to {@see ChatOption::MAX_AGENT_CALLS}.
     *
     * @param bool $finalAnswer Whether the sub-agent's answer is returned to the
     *        caller as is. When true, the result is a {@see ToolResponse::final()},
     *        so the calling run ends with it instead of sending it back to its model
     *        to be rewritten. Only successful answers are final.
     *
     * @throws \InvalidArgumentException If $maxCallsPerRun is negative.
     */
    public function __construct(
        string $name,
        string $description,
        ProviderInterface $provider,
        AgentProfile|string $profile,
        AgentMessageStrategy $messageStrategy = AgentMessageStrategy::TASK_ONLY,
        array $options = [],
        ?AgentMemory $memory = null,
        ?RememberStrategyInterface $rememberStrategy = null,
        ?int $maxCallsPerRun = null,
        bool $finalAnswer = false,
    ) {
        if ($maxCallsPerRun !== null && $maxCallsPerRun < 0) {
            throw new \InvalidArgumentException('maxCallsPerRun must not be negative.');
        }

        $this->name = $name;
        $this->description = $description;
        $this->provider = $provider;
        $this->profile = is_string($profile) ? AgentProfile::fromString($profile) : $profile;
        $this->messageStrategy = $messageStrategy;
        $this->options = $options;
        $this->conversationContext = [];
        $this->memory = $memory;
        $this->rememberStrategy = $rememberStrategy;
        $this->maxCallsPerRun = $maxCallsPerRun;
        $this->finalAnswer = $finalAnswer;
    }

    /**
     * Executes the agent tool outside of a tool loop.
     *
     * Runs the sub-agent as a top-level run that uses the token set with
     * {@see setCancellationToken()}. The tool loop does not call this method. It
     * calls {@see executeInRun()}, so a subclass that changes behavior must
     * override that method.
     *
     * @param array<string, mixed> $arguments The arguments provided by the AI model.
     *        Must include a 'task' key with the delegated task string.
     *
     * @return string|ToolResponse The sub-agent's response content.
     */
    public function execute(array $arguments): string|ToolResponse {
        return $this->executeInRun($arguments, RunContext::root($this->cancellationToken));
    }

    /**
     * Executes the agent tool as part of a run by delegating the task to the sub-agent.
     *
     * Builds the message list based on the configured strategy, merges
     * any tools from the profile into the options, and invokes the
     * provider's chat() method as a nested run of the given context. The token
     * and the nesting come from the context, so the same instance can run inside
     * itself without one run affecting the other.
     *
     * @param array<string, mixed> $arguments The arguments provided by the AI model.
     *        Must include a 'task' key with the delegated task string.
     * @param RunContext $run The run that called this tool.
     *
     * @return string|ToolResponse The sub-agent's response content.
     */
    public function executeInRun(array $arguments, RunContext $run): string|ToolResponse {
        $task = $arguments['task'];

        $boundaries = $this->profile->getDomainBoundaries();

        if ($boundaries !== null) {
            $decision = $boundaries->evaluate($task);
            $this->emitBoundaryTrace($decision);

            if ($decision->isBlocked() && !$decision->isShadow()) {
                return $decision->getRedirect();
            }
        }

        // A limit of the run tree stops the agent before it starts. The model gets
        // an error result so it can answer with what it has.
        $limit = $run->getStats()->findExceededLimit($run->getDepth() + 1, $this->name, $this->maxCallsPerRun);

        if ($limit !== null) {
            $run->emit(Status::AGENT_LIMIT_REACHED, [
                'agent' => $this->name,
                'tool_call_id' => $run->getToolCallId(),
                'limit' => $limit->getLimit(),
                'max' => $limit->getMax(),
            ]);

            return ToolResponse::error($limit->message($this->name));
        }

        $result = null;
        $error = null;

        try {
            if ($this->beforeRun !== null) {
                ($this->beforeRun)($arguments, $run);
            }

            return $this->runAgent($arguments, $run, $result);
        } catch (\Throwable $e) {
            $error = $e;

            throw $e;
        } finally {
            // Always runs, so state set up by the before hook is restored even when
            // the run, or the hook itself, threw.
            if ($this->afterRun !== null) {
                ($this->afterRun)($arguments, $run, $result, $error);
            }
        }
    }

    /**
     * Returns the conversation context messages.
     *
     * @return Message[] The conversation context.
     */
    public function getConversationContext(): array {
        return $this->conversationContext;
    }

    /**
     * Returns a description of what this agent tool does.
     *
     * @return string The tool description.
     */
    public function getDescription(): string {
        return $this->description;
    }

    /**
     * Returns the agent's long-term memory, if set.
     *
     * @return AgentMemory|null The memory instance or null.
     */
    public function getMemory(): ?AgentMemory {
        return $this->memory;
    }

    /**
     * Returns the message strategy.
     *
     * @return AgentMessageStrategy The strategy controlling context passing.
     */
    public function getMessageStrategy(): AgentMessageStrategy {
        return $this->messageStrategy;
    }

    /**
     * Returns the unique name of this agent tool.
     *
     * @return string The tool name.
     */
    public function getName(): string {
        return $this->name;
    }

    /**
     * Returns the extra options for the agent's chat() call.
     *
     * @return array<string, mixed> The options.
     */
    public function getOptions(): array {
        return $this->options;
    }

    /**
     * Returns the JSON Schema definition for the tool's parameters.
     *
     * The agent tool accepts a single 'task' parameter describing
     * the work to delegate to the sub-agent.
     *
     * @return array<string, mixed> The parameter schema.
     */
    public function getParameters(): array {
        return [
            'type' => 'object',
            'properties' => [
                'task' => [
                    'type' => 'string',
                    'description' => 'The task or question to delegate to this agent.',
                ],
            ],
            'required' => ['task'],
        ];
    }

    /**
     * Returns the maximum number of times this agent may run in one request.
     *
     * @return int|null The limit, or null when there is none.
     */
    public function getMaxCallsPerRun(): ?int {
        return $this->maxCallsPerRun;
    }

    /**
     * Returns the agent profile.
     *
     * @return AgentProfile The profile.
     */
    public function getProfile(): AgentProfile {
        return $this->profile;
    }

    /**
     * Returns the AI provider used by the sub-agent.
     *
     * @return ProviderInterface The provider.
     */
    public function getProvider(): ProviderInterface {
        return $this->provider;
    }

    /**
     * Returns the remember strategy, if set.
     *
     * @return RememberStrategyInterface|null The strategy or null.
     */
    public function getRememberStrategy(): ?RememberStrategyInterface {
        return $this->rememberStrategy;
    }

    /**
     * Returns whether the sub-agent's answer is the final answer of the calling run.
     *
     * @return bool True when the agent returns {@see ToolResponse::final()} results.
     */
    public function isFinalAnswer(): bool {
        return $this->finalAnswer;
    }

    /**
     * Sets the cancellation token used when the tool runs through execute().
     *
     * The tool loop no longer uses this method. It passes the token of the run to
     * {@see executeInRun()}. When a token is set, it takes precedence over a
     * token supplied in the constructor options.
     *
     * @deprecated Pass a run context to {@see executeInRun()} instead.
     *
     * @param CancellationToken|null $token The outer run's token, or null to clear.
     */
    public function setCancellationToken(?CancellationToken $token): void {
        $this->cancellationToken = $token;
    }

    /**
     * Sets the conversation context messages for FULL_HISTORY mode.
     *
     * @param Message[] $messages The conversation messages to include.
     */
    public function setConversationContext(array $messages): void {
        $this->conversationContext = $messages;
    }

    /**
     * Sets the agent's long-term memory.
     *
     * @param AgentMemory|null $memory The memory instance or null to disable.
     */
    public function setMemory(?AgentMemory $memory): void {
        $this->memory = $memory;
    }

    /**
     * Sets the remember strategy for extracting facts from conversations.
     *
     * @param RememberStrategyInterface|null $strategy The strategy or null to disable.
     */
    public function setRememberStrategy(?RememberStrategyInterface $strategy): void {
        $this->rememberStrategy = $strategy;
    }

    /**
     * Sets the hooks that wrap each run of the agent.
     *
     * `$before` runs before the sub-agent is called, `$after` runs when the run
     * has ended. `$after` always runs, as in a `finally`, so state that `$before`
     * set up can be restored even when the run throws. Neither runs when the domain
     * boundaries of the profile block the task, because no run starts. A
     * hook that throws propagates its exception. Pass null to remove a hook.
     *
     * Signatures:
     * - `$before`: `function (array $arguments, RunContext $run): void`
     * - `$after`: `function (array $arguments, RunContext $run, ?RunResult $result, ?\Throwable $error): void`.
     *   `$result` is the result reported to the calling run, or null when the run
     *   never reached the sub-agent. `$error` is the exception that ended the run, or null.
     *
     * @param callable|null $before The hook to run before each run.
     * @param callable|null $after The hook to run after each run.
     */
    public function setRunHooks(?callable $before, ?callable $after): void {
        $this->beforeRun = $before;
        $this->afterRun = $after;
    }

    /**
     * Sets a function that chooses the tools of the sub-agent for each run.
     *
     * The function is called at the start of every run with the arguments of the
     * call and the run context, and the tools it returns replace the tools of the
     * profile for that run. Use it when the tools depend on who is asking. Leaving
     * agent tools out of the list also keeps agents from nesting further. Pass null
     * to use the tools of the profile again.
     *
     * Signature: `function (array $arguments, RunContext $run): ToolInterface[]`
     *
     * @param callable|null $resolver The function, or null to remove it.
     */
    public function setToolsResolver(?callable $resolver): void {
        $this->toolsResolver = $resolver;
    }

    /**
     * Emits status and metric events for a boundary decision.
     *
     * Routes through the provider's status emitter and metrics callback when
     * available (all AbstractClient-based providers expose them), so guardrail
     * activity is traceable through the same observability stack as chat calls.
     * No-ops silently when the provider does not expose these hooks.
     *
     * @param BoundaryDecision $decision The decision to report.
     */
    private function emitBoundaryTrace(BoundaryDecision $decision): void {
        $data = array_merge($decision->toArray(), ['agent' => $this->name]);

        if (method_exists($this->provider, 'getStatusEmitter')) {
            $emitter = $this->provider->getStatusEmitter();
            $status = $decision->isBlocked() && !$decision->isShadow()
                ? Status::BOUNDARY_REDIRECT
                : Status::BOUNDARY_ALLOWED;
            $emitter->emit($status, $data);
        }

        if (method_exists($this->provider, 'getMetricsCallback')) {
            $callback = $this->provider->getMetricsCallback();

            if ($callback !== null) {
                $event = $decision->isBlocked() ? 'boundary.blocked' : 'boundary.allowed';
                $callback($event, array_merge($data, ['timestamp' => (int) (microtime(true) * 1000)]));
            }
        }
    }

    /**
     * Returns the tools the sub-agent gets for this run.
     *
     * Uses the tools resolver when one is set, and the tools of the profile otherwise.
     *
     * @param array<string, mixed> $arguments The arguments provided by the AI model.
     * @param RunContext $run The run that called this tool.
     *
     * @return ToolInterface[] The tools.
     *
     * @throws \UnexpectedValueException If the resolver does not return a list of tools.
     */
    private function resolveTools(array $arguments, RunContext $run): array {
        if ($this->toolsResolver === null) {
            return $this->profile->getTools();
        }

        $tools = ($this->toolsResolver)($arguments, $run);

        if (!is_array($tools)) {
            throw new \UnexpectedValueException('The tools resolver of agent "'.$this->name.'" must return an array of tools.');
        }

        foreach ($tools as $tool) {
            if (!$tool instanceof ToolInterface) {
                throw new \UnexpectedValueException('The tools resolver of agent "'.$this->name.'" returned a value that is not a tool.');
            }
        }

        return array_values($tools);
    }

    /**
     * Runs the sub-agent for one task and reports the run to the calling run.
     *
     * @param array<string, mixed> $arguments The arguments provided by the AI model.
     * @param RunContext $run The run that called this tool.
     * @param RunResult|null $result Receives the result that was reported, whether
     *        the run succeeded or failed.
     *
     * @return string|ToolResponse The sub-agent's response content.
     */
    private function runAgent(array $arguments, RunContext $run, ?RunResult &$result): string|ToolResponse {
        $task = $arguments['task'];
        $messages = [];
        $systemPrompt = $this->profile->render();

        if ($this->memory !== null) {
            $memories = $this->memory->recall($task);

            if (!empty($memories)) {
                $systemPrompt .= "\n\n## Relevant Knowledge (from memory)\n";

                foreach ($memories as $m) {
                    $systemPrompt .= "- ".$m->getText()."\n";
                }
            }
        }

        $messages[] = new Message(Role::SYSTEM, $systemPrompt);

        if ($this->messageStrategy === AgentMessageStrategy::FULL_HISTORY) {
            foreach ($this->conversationContext as $message) {
                $messages[] = $message;
            }
        }

        $messages[] = new Message(Role::USER, $task);

        $options = $this->options;
        $profileTools = $this->resolveTools($arguments, $run);

        // The outer run's token wins over one set in the constructor options,
        // so cancelling the outer run reaches the nested chat() call.
        if ($run->getCancellationToken() !== null) {
            $options[ChatOption::CANCELLATION_TOKEN] = $run->getCancellationToken();
        }

        // The nested run is a child of the calling run: one level deeper, counted
        // as an agent call, and sharing its limits and results.
        $child = $run->child($this->name);
        $options[ChatOption::RUN_CONTEXT] = $child;

        if (!empty($profileTools)) {
            $options[ChatOption::TOOLS] = $profileTools;
            $options[ChatOption::AUTO_EXECUTE_TOOLS] = true;
        }

        $start = microtime(true);
        $toolCallId = $run->getToolCallId();
        $run->emit(Status::AGENT_STARTED, ['agent' => $this->name, 'tool_call_id' => $toolCallId]);

        try {
            $response = $this->provider->chat($messages, $options);
        } catch (\Throwable $e) {
            // A failed run still cost what its requests cost. Report it so the
            // total is not under-counted, then let the failure propagate.
            $run->emit(Status::AGENT_FAILED, [
                'agent' => $this->name,
                'tool_call_id' => $toolCallId,
                'duration_ms' => (int) ((microtime(true) - $start) * 1000),
                'ok' => false,
                'error' => $e->getMessage(),
            ]);
            $result = new RunResult(
                $this->name,
                '',
                $child->getTrace()->getUsage(),
                $child->getTrace()->getRequestCount(),
                $child->getTrace()->getToolCalls(),
                (int) ((microtime(true) - $start) * 1000),
                $e->getMessage(),
                $child->getTrace()->getCost()
            );
            $run->getStats()->addResult($result);

            throw $e;
        }

        // The run stopped because the time budget was spent (ADR-0067).
        $timeLimited = $response->getFinishReason() === ChatResponse::FINISH_TIME_LIMIT;

        // Report the nested run to the top-level run: what it cost and what it did.
        $result = new RunResult(
            $this->name,
            $response->getModel(),
            $response->getUsage(),
            $child->getTrace()->getRequestCount(),
            $child->getTrace()->getToolCalls(),
            (int) ((microtime(true) - $start) * 1000),
            null,
            $child->getTrace()->getCost() ?? $response->getCost(),
            $timeLimited
        );
        $run->getStats()->addResult($result);
        $run->emit(Status::AGENT_COMPLETED, [
            'agent' => $this->name,
            'tool_call_id' => $toolCallId,
            'duration_ms' => (int) ((microtime(true) - $start) * 1000),
            'ok' => true,
        ] + ($timeLimited ? ['time_limited' => true] : []));

        if ($this->memory !== null && $this->rememberStrategy !== null) {
            $facts = $this->rememberStrategy->extract($this->conversationContext, $response->getMessage()->getContent());

            foreach ($facts as $fact) {
                $this->memory->remember($fact, ['source' => 'agent:'.$this->name]);
            }
        }

        $content = $response->getMessage()->getContent();

        // A cut-short answer may be incomplete, so it is never a final answer: the
        // parent reads the note and decides.
        if ($timeLimited) {
            return $content."\n\n".'[The agent "'.$this->name.'" stopped at the time limit of '
                .$run->getStats()->getTimeLimit().' seconds, so its answer may be incomplete.]';
        }

        return $this->finalAnswer ? ToolResponse::final($content) : $content;
    }
}
