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
    ) {
        $this->name = $name;
        $this->description = $description;
        $this->provider = $provider;
        $this->profile = is_string($profile) ? AgentProfile::fromString($profile) : $profile;
        $this->messageStrategy = $messageStrategy;
        $this->options = $options;
        $this->conversationContext = [];
        $this->memory = $memory;
        $this->rememberStrategy = $rememberStrategy;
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
        $profileTools = $this->profile->getTools();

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
            $run->getStats()->addResult(new RunResult(
                $this->name,
                '',
                $child->getTrace()->getUsage(),
                $child->getTrace()->getRequestCount(),
                $child->getTrace()->getToolCalls(),
                (int) ((microtime(true) - $start) * 1000),
                $e->getMessage(),
                $child->getTrace()->getCost()
            ));

            throw $e;
        }

        // Report the nested run to the top-level run: what it cost and what it did.
        $run->getStats()->addResult(new RunResult(
            $this->name,
            $response->getModel(),
            $response->getUsage(),
            $child->getTrace()->getRequestCount(),
            $child->getTrace()->getToolCalls(),
            (int) ((microtime(true) - $start) * 1000),
            null,
            $child->getTrace()->getCost() ?? $response->getCost()
        ));
        $run->emit(Status::AGENT_COMPLETED, [
            'agent' => $this->name,
            'tool_call_id' => $toolCallId,
            'duration_ms' => (int) ((microtime(true) - $start) * 1000),
            'ok' => true,
        ]);

        if ($this->memory !== null && $this->rememberStrategy !== null) {
            $facts = $this->rememberStrategy->extract($this->conversationContext, $response->getMessage()->getContent());

            foreach ($facts as $fact) {
                $this->memory->remember($fact, ['source' => 'agent:'.$this->name]);
            }
        }

        return $response->getMessage()->getContent();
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
}
