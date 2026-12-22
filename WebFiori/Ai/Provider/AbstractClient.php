<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai\Provider;

use WebFiori\Ai\Audit\AuditTrait;
use WebFiori\Ai\Cache\CacheConfig;
use WebFiori\Ai\Cache\CachedResponse;
use WebFiori\Ai\Cache\CacheInterface;
use WebFiori\Ai\Cache\CacheKeyGenerator;
use WebFiori\Ai\Cancellation\CancellationToken;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Context\ContextWindowConfig;
use WebFiori\Ai\Context\ContextWindowStrategyInterface;
use WebFiori\Ai\Context\SummarizingWindowStrategy;
use WebFiori\Ai\Context\TokenEstimator;
use WebFiori\Ai\Context\ToolCallGrouping;
use WebFiori\Ai\Context\ToolLoopOverflowBehavior;
use WebFiori\Ai\ContextUsage;
use WebFiori\Ai\CostEstimate;
use WebFiori\Ai\CostResult;
use WebFiori\Ai\EmbeddingResponse;
use WebFiori\Ai\Exception\AiException;
use WebFiori\Ai\Exception\AuthenticationException;
use WebFiori\Ai\Exception\ContextOverflowException;
use WebFiori\Ai\Exception\HttpErrorResponseException;
use WebFiori\Ai\Exception\HttpException;
use WebFiori\Ai\Exception\InvalidConfigException;
use WebFiori\Ai\Exception\OperationCancelledException;
use WebFiori\Ai\Exception\ProviderException;
use WebFiori\Ai\Exception\RateLimitException;
use WebFiori\Ai\Exception\ResumeStateException;
use WebFiori\Ai\Exception\StreamingException;
use WebFiori\Ai\Exception\UnsupportedFeatureException;
use WebFiori\Ai\Exception\UnsupportedParameterException;
use WebFiori\Ai\Http\CurlHttpClient;
use WebFiori\Ai\Http\HttpClientInterface;
use WebFiori\Ai\Http\HttpRequest;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Http\RateLimitAwareHttpClient;
use WebFiori\Ai\Http\RetryableHttpClient;
use WebFiori\Ai\ImageRequest;
use WebFiori\Ai\ImageResponse;
use WebFiori\Ai\LoggerTrait;
use WebFiori\Ai\Message;
use WebFiori\Ai\MetricsTrait;
use WebFiori\Ai\ModelAliases;
use WebFiori\Ai\NullStatusEmitter;
use WebFiori\Ai\PricingConfig;
use WebFiori\Ai\RateLimitStatus;
use WebFiori\Ai\Redaction\RedactionConfig;
use WebFiori\Ai\Redaction\RedactionService;
use WebFiori\Ai\RetryConfig;
use WebFiori\Ai\Role;
use WebFiori\Ai\Run\PausedRun;
use WebFiori\Ai\Run\PendingInput;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunLimit;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Run\RunStats;
use WebFiori\Ai\Run\RunTimeScope;
use WebFiori\Ai\Status;
use WebFiori\Ai\StatusEmitterInterface;
use WebFiori\Ai\Temperature\ChatContext;
use WebFiori\Ai\Temperature\TemperatureStrategyInterface;
use WebFiori\Ai\Tool\AgentMemory;
use WebFiori\Ai\Tool\AgentMessageStrategy;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\DomainBoundaries;
use WebFiori\Ai\Tool\InputAwareToolInterface;
use WebFiori\Ai\Tool\RememberStrategyInterface;
use WebFiori\Ai\Tool\RunAwareToolInterface;
use WebFiori\Ai\Tool\ToolCall;
use WebFiori\Ai\Tool\ToolInterface;
use WebFiori\Ai\Tool\ToolResponse;
use WebFiori\Ai\Tool\ToolResult;
use WebFiori\Ai\Usage;

/**
 * Base class for AI provider implementations.
 *
 * Provides shared functionality for configuration management, HTTP client
 * handling, logging, caching, and the template for provider-specific operations.
 * Concrete providers extend this class and implement the abstract methods
 * to handle their specific API formats.
 *
 * @author Ibrahim
 */
abstract class AbstractClient implements ProviderInterface {
    /**
     * Options that ChatOption::RETRY_WITHOUT_REFUSED_HINTS may drop. They tune the
     * answer; options that change what the answer is are never dropped.
     *
     * @var string[]
     */
    private const SAMPLING_HINTS = ['frequency_penalty', 'presence_penalty', 'temperature', 'top_k', 'top_p'];
    /**
     * Cache implementation for storing responses.
     *
     * @var CacheInterface|null
     */
    private ?CacheInterface $cache = null;

    /**
     * Cache configuration.
     *
     * @var CacheConfig
     */
    private CacheConfig $cacheConfig;

    /**
     * Cache key generator.
     *
     * @var CacheKeyGenerator
     */
    private CacheKeyGenerator $cacheKeyGenerator;

    /**
     * Provider configuration options (array form for backward compatibility).
     *
     * @var array<string, mixed>
     */
    private array $config;

    /**
     * Provider configuration object.
     *
     * @var ClientConfig
     */
    private ClientConfig $configObject;

    /**
     * Context window management strategy.
     *
     * @var ContextWindowStrategyInterface|null
     */
    private ?ContextWindowStrategyInterface $contextStrategy = null;

    /**
     * Model context window size table for ceiling inference.
     *
     * Lazily initialized with built-in defaults on first access.
     *
     * @var ContextWindowConfig|null
     */
    private ?ContextWindowConfig $contextWindowConfig = null;

    /**
     * The HTTP client used for making API requests.
     *
     * @var HttpClientInterface
     */
    private HttpClientInterface $httpClient;

    /**
     * Agent memory for persistent knowledge storage.
     *
     * @var AgentMemory|null
     */
    private ?AgentMemory $memory = null;

    /**
     * Model alias registry.
     *
     * @var ModelAliases|null
     */
    private ?ModelAliases $modelAliases = null;

    /**
     * Pricing configuration for cost calculation.
     *
     * @var PricingConfig|null
     */
    private ?PricingConfig $pricing = null;

    /**
     * Strategy for extracting facts from conversations.
     *
     * @var RememberStrategyInterface|null
     */
    private ?RememberStrategyInterface $rememberStrategy = null;

    /**
     * Status emitter for real-time progress tracking.
     *
     * @var StatusEmitterInterface
     */
    private StatusEmitterInterface $statusEmitter;

    /**
     * Temperature strategy for automatic temperature selection.
     *
     * @var TemperatureStrategyInterface|null
     */
    private ?TemperatureStrategyInterface $temperatureStrategy = null;

    /**
     * Token estimator for counting tokens.
     *
     * @var TokenEstimator
     */
    private TokenEstimator $tokenEstimator;

    /**
     * Creates a new provider instance.
     *
     * @param ClientConfig $config Provider configuration object.
     *
     * @throws InvalidConfigException If required configuration is missing.
     */
    public function __construct(ClientConfig $config) {
        $this->configObject = $config;
        $this->config = $config->toArray();
        $this->httpClient = new CurlHttpClient(
            $config->timeout,
            $config->connectTimeout
        );
        $this->cacheConfig = new CacheConfig(enabled: false);
        $this->cacheKeyGenerator = new CacheKeyGenerator();
        $this->tokenEstimator = new TokenEstimator();
        $this->statusEmitter = new NullStatusEmitter();
        $this->initAuditTrait();
        $this->validateConfig($this->config);
    }

    /**
     * Sends a chat completion request and returns the full response.
     *
     * Handles logging, request building, HTTP transport, response parsing,
     * and error mapping. Delegates provider-specific logic to abstract methods.
     *
     * If caching is enabled and the request is cacheable (based on temperature
     * settings), cached responses are returned when available.
     *
     * If a context window strategy is set, messages are automatically truncated
     * to fit within the configured token limit.
     *
     * @param Message[] $messages An array of messages forming the conversation.
     * @param array<string, mixed> $options Additional options (e.g., temperature,
     *        max_tokens, model override).
     *
     * @return ChatResponse The AI-generated response.
     *
     * @throws AuthenticationException If credentials are invalid.
     * @throws RateLimitException If the rate limit is exceeded.
     * @throws ProviderException If the provider returns an error.
     * @throws HttpException If a transport error occurs.
     * @throws ContextOverflowException If using NoTruncationStrategy
     *         and context exceeds the limit.
     */
    public function chat(array $messages, array $options = []): ChatResponse {
        $model = $options[ChatOption::MODEL] ?? $this->getConfig('model');

        // Resolve model alias if registry is set
        if ($this->modelAliases !== null && $model !== null) {
            $model = $this->modelAliases->resolve($model, $this->getName());
            $options[ChatOption::MODEL] = $model;
        }

        // Options the configuration says this model must not receive (ADR-0065).
        $options = $this->applyDropOptions($options, $model);

        $startTime = microtime(true);
        $autoExecute = $options[ChatOption::AUTO_EXECUTE_TOOLS] ?? false;
        $tools = $options[ChatOption::TOOLS] ?? [];

        // Resuming a paused run (ADR-0066): every check runs before any request.
        // The conversation comes from the state, without the assistant turn that
        // asked, which the tool loop adds back with the answered results.
        $resumeFrom = $this->resolveResume($messages, $options);
        $answers = [];

        if ($resumeFrom !== null) {
            $answers = $this->checkResumable($resumeFrom, $options, $tools);
            $messages = array_slice($resumeFrom->getMessages(), 0, -1);
        }

        $temperature = $options[ChatOption::TEMPERATURE] ?? null;

        // Apply temperature strategy if set and temperature not explicitly provided
        if ($temperature === null && $this->temperatureStrategy !== null) {
            $chatContext = new ChatContext($messages, $options);
            $temperature = $this->temperatureStrategy->temperature($chatContext);
            $options[ChatOption::TEMPERATURE] = $temperature;
        }

        // Recall relevant memories and inject into messages. A resumed run had
        // them injected when it started.
        if ($this->memory !== null && $resumeFrom === null) {
            $messages = $this->recallAndInjectMemories($messages);
        }

        $requestId = $options[ChatOption::REQUEST_ID] ?? uniqid('req_', true);
        $run = $resumeFrom !== null
            ? $this->resumeRunContext($resumeFrom, $answers, $model, $options)
            : $this->resolveRunContext($options);
        $endedByTool = null;
        // At most one retry without a refused sampling hint per call (ADR-0065).
        $retried = false;

        // Resolve mid-loop (between-tool-iterations) truncation configuration
        // up front so misconfiguration fails fast, before any HTTP call.
        $truncateBetweenIterations = ($options[ChatOption::TRUNCATE_BETWEEN_TOOL_ITERATIONS] ?? false) === true;
        $overflowBehavior = $options[ChatOption::TOOL_LOOP_OVERFLOW_BEHAVIOR] ?? ToolLoopOverflowBehavior::DROP_OLDEST;
        $loopSummarizer = null;

        if ($truncateBetweenIterations && $this->contextStrategy !== null
            && $overflowBehavior === ToolLoopOverflowBehavior::SUMMARIZE) {
            $loopSummarizer = $options[ChatOption::TOOL_LOOP_SUMMARIZER] ?? null;

            if ($loopSummarizer === null && $this->contextStrategy instanceof SummarizingWindowStrategy) {
                $loopSummarizer = $this->contextStrategy->getSummarizer();
            }

            if (!$loopSummarizer instanceof ProviderInterface) {
                throw new InvalidConfigException(
                    'ChatOption::TOOL_LOOP_OVERFLOW_BEHAVIOR=SUMMARIZE requires a summarizer: '
                    .'set ChatOption::TOOL_LOOP_SUMMARIZER to a ProviderInterface, '
                    .'or configure a SummarizingWindowStrategy as the context strategy.'
                );
            }
        }

        // Domain-boundary guardrail: short-circuit off-topic requests before
        // any HTTP call when a DomainBoundaries instance is supplied.
        // A resumed run passed the check when it started.
        $boundaries = $options[ChatOption::DOMAIN_BOUNDARIES] ?? null;

        if ($boundaries instanceof DomainBoundaries && $resumeFrom === null) {
            $boundaryResponse = $this->applyDomainBoundaries(
                $boundaries,
                $messages,
                $model,
                $requestId,
                $run
            );

            if ($boundaryResponse !== null) {
                return $boundaryResponse;
            }
        }

        $this->emitStatus($run, Status::PREPARING, [
            'model' => $model,
            'message_count' => count($messages),
            'tool_count' => count($tools),
        ]);

        // Apply context window strategy if set. A resumed run applies it in the
        // tool loop, once the answers are part of the conversation.
        if ($resumeFrom === null) {
            if ($this->contextStrategy !== null) {
                $this->emitStatus($run, Status::TRUNCATING_CONTEXT, []);
            }
            $messages = $this->applyContextStrategy($messages, $tools);
        }

        // Check cache (skip if auto_execute_tools is enabled due to side effects)
        $cacheKey = null;
        $shouldCache = !$autoExecute && $this->cache !== null
            && $this->cacheConfig->shouldCacheChat($temperature);

        if ($shouldCache) {
            $cacheKey = $this->cacheKeyGenerator->forChat(
                $this->getName(),
                $model,
                $messages,
                $options
            );

            $cached = $this->cache->get($cacheKey);

            if ($cached !== null) {
                $this->logInfo('Chat cache hit', [
                    'provider' => $this->getName(),
                    'model' => $model,
                    'cache_key' => $cacheKey,
                ]);

                $this->emitMetric('cache.hit', array_merge(
                    $this->buildBaseMetricData($requestId, $this->getName(), $model),
                    ['key' => $cacheKey]
                ));

                $this->emitStatus($run, Status::CACHE_HIT, ['key' => $cacheKey]);

                return $cached->getData();
            }

            $this->emitMetric('cache.miss', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $model),
                ['key' => $cacheKey]
            ));

            $this->emitStatus($run, Status::CACHE_MISS, []);
        }

        $this->logInfo('Chat request started', [
            'provider' => $this->getName(),
            'model' => $model,
            'message_count' => count($messages),
        ]);

        $this->emitMetric('request.sent', array_merge(
            $this->buildBaseMetricData($requestId, $this->getName(), $model),
            ['endpoint' => 'chat', 'method' => 'POST']
        ));

        try {
            $httpResponse = null;

            if ($resumeFrom === null) {
                $this->emitStatus($run, Status::SENDING_REQUEST, [
                    'model' => $model,
                    'iteration' => 0,
                ]);

                $request = $this->buildChatRequest($messages, $options);
                $request = $request->withCancellationToken($this->cancellationFrom($options));
                [$request, $httpResponse] = $this->sendChatRequest(
                    $request,
                    fn (array $retryOptions): HttpRequest => $this->buildChatRequest($messages, $retryOptions)
                        ->withCancellationToken($this->cancellationFrom($retryOptions)),
                    $options,
                    $model,
                    $run,
                    $retried
                );
                $response = $this->parseChatResponse($httpResponse);
                $this->recordResponse($run, $response);
                $requestUsages = [$response->getUsage()];
            } else {
                // The tool loop continues with the assistant turn that asked. No
                // request was sent for it in this call.
                $response = new ChatResponse($resumeFrom->getMessages()[count($resumeFrom->getMessages()) - 1], $resumeFrom->getModel());
                $requestUsages = [$resumeFrom->getUsage()];
            }

            $maxIterations = $options[ChatOption::MAX_TOOL_ITERATIONS] ?? 10;

            if ($autoExecute && count($tools) > 0) {
                // A resumed run continues the count of the run that paused.
                $iteration = $resumeFrom !== null ? $resumeFrom->getIteration() - 1 : 0;
                $timeStopped = false;
                $parallelTools = $options[ChatOption::PARALLEL_TOOL_EXECUTION] ?? true;
                $formattedCount = count($messages); // Track how many messages are already formatted
                $cancellationToken = $this->cancellationFrom($options);

                while ($resumeFrom !== null || ($response->hasToolCalls() && $iteration < $maxIterations)) {
                    // Abort promptly if cancelled between iterations (e.g. during
                    // a long multi-tool turn), rather than only at the next HTTP
                    // boundary.
                    $cancellationToken?->throwIfCancelled();

                    $iteration++;
                    $rebuild = false;
                    $messages[] = $response->getMessage();

                    $toolCalls = $response->getMessage()->getToolCalls();
                    $toolResults = $resumeFrom !== null
                        ? $this->resumedToolResults($resumeFrom, $answers, $tools, $toolCalls, $parallelTools, $messages, $run)
                        : $this->executeTools($tools, $toolCalls, $parallelTools, $messages, $run);

                    // A tool asked the user a question: stop here and hand the state
                    // of the run to the caller (ADR-0066).
                    $pausedRun = $this->pauseRun($toolResults, $messages, $iteration, $model, $run, $requestUsages);

                    if ($pausedRun !== null) {
                        $response = new ChatResponse(
                            new Message(Role::ASSISTANT, ''),
                            $response->getModel(),
                            $pausedRun->getUsage(),
                            ChatResponse::FINISH_PAUSED,
                            null,
                            [],
                            $pausedRun
                        );

                        break;
                    }

                    foreach ($toolResults as $toolCallId => $result) {
                        $this->logDebug('Tool executed', [
                            'tool' => $result['name'],
                            'iteration' => $iteration,
                            'duration_ms' => $result['duration_ms'],
                        ]);

                        $messages[] = new Message(
                            Role::TOOL,
                            '',
                            [],
                            new ToolResult($toolCallId, $result['output'], $result['name'], $result['parts'])
                        );
                    }

                    // Every tool of this iteration produced the final answer, so
                    // asking the model again would only make it repeat it.
                    $finalResponse = $this->finalToolResponse($toolResults, $response->getModel());

                    if ($finalResponse !== null) {
                        $response = $finalResponse;
                        $endedByTool = implode(',', array_column($toolResults, 'name'));

                        break;
                    }

                    // Re-apply the context window strategy *between* iterations
                    // when opted in, keeping the accumulating conversation within
                    // budget. Pairing-safe truncation removes whole tool-call
                    // groups, so outgoing requests stay provider-valid.
                    if ($resumeFrom !== null) {
                        // The first request of a resumed run: no earlier request to
                        // extend, and the context strategy sees the answers.
                        $resumeFrom = null;

                        if ($this->contextStrategy !== null) {
                            $this->emitStatus($run, Status::TRUNCATING_CONTEXT, ['iteration' => $iteration]);
                        }
                        $messages = $this->applyContextStrategy($messages, $tools);
                        $rebuild = true;
                    } elseif ($truncateBetweenIterations && $this->contextStrategy !== null) {
                        $messagesBeforeTruncation = $messages;
                        $messages = $this->truncateBetweenToolIterations(
                            $messages,
                            $tools,
                            $overflowBehavior,
                            $loopSummarizer
                        );

                        // Compared by identity, not by count: replacing messages
                        // (for example with a summary) can keep the count equal.
                        if ($messages !== $messagesBeforeTruncation) {
                            // Messages were removed or replaced, so the previous
                            // request no longer corresponds to the leading messages
                            // and cannot be extended. Build the next request from
                            // scratch instead of asking a provider to append to it.
                            $this->emitStatus($run, Status::TRUNCATING_CONTEXT, [
                                'iteration' => $iteration,
                            ]);
                            $rebuild = true;
                        }
                    }

                    // A cancel that landed during tool execution must stop the
                    // loop here, before the next provider round-trip is issued.
                    $cancellationToken?->throwIfCancelled();

                    // A spent time budget starts no new request (ADR-0067). The
                    // top-level run asks the model once more without tools below,
                    // a nested run returns the text it has.
                    if ($run->getStats()->isTimeSpent()) {
                        $this->reportTimeLimit($run);
                        $timeStopped = true;

                        break;
                    }

                    if ($rebuild) {
                        $request = $this->buildChatRequest($messages, $options)
                            ->withCancellationToken($cancellationToken);
                    } else {
                        // Messages were only appended: pass all messages plus the
                        // slice added since the last request, so a provider can
                        // extend the previous request instead of re-formatting.
                        $newMessages = array_slice($messages, $formattedCount);
                        $request = $this->buildIncrementalChatRequest($request, $messages, $newMessages, $options);
                    }

                    $formattedCount = count($messages);

                    $this->emitStatus($run, Status::SENDING_REQUEST, [
                        'model' => $model,
                        'iteration' => $iteration,
                    ]);

                    [$request, $httpResponse] = $this->sendChatRequest(
                        $request,
                        fn (array $retryOptions): HttpRequest => $this->buildChatRequest($messages, $retryOptions)
                            ->withCancellationToken($cancellationToken),
                        $options,
                        $model,
                        $run,
                        $retried
                    );
                    $response = $this->parseChatResponse($httpResponse);
                    $this->recordResponse($run, $response);
                    $requestUsages[] = $response->getUsage();
                }

                if ($timeStopped) {
                    $response = $this->finishAfterTimeLimit($response, $messages, $options, $model, $requestId, $cancellationToken, $run, $retried, $requestUsages);
                }

                // Final synthesis pass (ADR-0059): the loop exited while the
                // model still wanted tools and the iteration cap was hit. The
                // dangling tool-call message in $response was never appended to
                // $messages, so $messages already ends at the last completed
                // tool round (Option A). Issue one tools-off request so the
                // model answers in text instead of returning tool calls.
                if (($options[ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS] ?? false)
                    && $iteration >= $maxIterations
                    && $response->hasToolCalls()
                ) {
                    $response = $this->runFinalSynthesis($messages, $options, $model, $requestId, $cancellationToken, $run, $retried);
                    $requestUsages[] = $response->getUsage();
                }

                // The response describes the last request only, or no request when
                // a tool ended the loop. Report the usage of every request the tool
                // loop sent (issue #216).
                if (count($requestUsages) > 1 || $endedByTool !== null) {
                    $response = new ChatResponse(
                        $response->getMessage(),
                        $response->getModel(),
                        Usage::sum($requestUsages),
                        $response->getFinishReason(),
                        $response->getRequestId(),
                        [],
                        $response->getPausedRun()
                    );
                }
            }

            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $this->logInfo('Chat request completed', [
                'provider' => $this->getName(),
                'model' => $response->getModel(),
                'finish_reason' => $response->getFinishReason(),
                'duration_ms' => $durationMs,
                'prompt_tokens' => $response->getUsage()?->getPromptTokens(),
                'completion_tokens' => $response->getUsage()?->getCompletionTokens(),
                'total_tokens' => $response->getUsage()?->getTotalTokens(),
                'cached_tokens' => $response->getUsage()?->getCachedTokens(),
                'cache_write_tokens' => $response->getUsage()?->getCacheWriteTokens(),
            ]);

            $this->emitMetric('request.completed', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $response->getModel()),
                [
                    'status_code' => $httpResponse?->getStatusCode(),
                    'latency_ms' => $durationMs,
                    'prompt_tokens' => $response->getUsage()?->getPromptTokens(),
                    'completion_tokens' => $response->getUsage()?->getCompletionTokens(),
                    'total_tokens' => $response->getUsage()?->getTotalTokens(),
                    'cached_tokens' => $response->getUsage()?->getCachedTokens(),
                    'cache_write_tokens' => $response->getUsage()?->getCacheWriteTokens(),
                ]
            ));

            // Attach request ID to response — preserve provider-assigned ID
            // (e.g., interaction_id from Google Interactions API) if present
            $response = new ChatResponse(
                $response->getMessage(),
                $response->getModel(),
                $response->getUsage(),
                $response->getFinishReason(),
                $response->getRequestId() ?? $requestId,
                $this->nestedRunsOf($run),
                $response->getPausedRun()
            );

            // Calculate and attach cost if pricing is configured
            $cost = $this->calculateCost($response->getModel(), $response->getUsage());

            if ($cost !== null) {
                $response->setCost($cost);
            }

            // Store in cache
            if ($shouldCache && $cacheKey !== null) {
                $this->cache->set(
                    $cacheKey,
                    new CachedResponse($response, 'chat'),
                    $this->cacheConfig->getDefaultTtl()
                );

                $this->logDebug('Chat response cached', [
                    'cache_key' => $cacheKey,
                    'ttl' => $this->cacheConfig->getDefaultTtl(),
                ]);
            }

            // Emit audit entry
            $auditEntry = array_merge(
                $this->buildBaseAuditEntry(
                    $requestId,
                    'chat',
                    $this->getName(),
                    $response->getModel(),
                    $options['audit_context'] ?? []
                ),
                [
                    'status' => 'success',
                    'duration_ms' => $durationMs,
                    'tokens' => [
                        'prompt' => $response->getUsage()?->getPromptTokens(),
                        'completion' => $response->getUsage()?->getCompletionTokens(),
                        'total' => $response->getUsage()?->getTotalTokens(),
                        'cached' => $response->getUsage()?->getCachedTokens(),
                        'cache_write' => $response->getUsage()?->getCacheWriteTokens(),
                    ],
                    'error' => null,
                ]
            );

            if ($this->auditConfig->isIncludeMessages()) {
                $auditEntry['messages'] = $this->serializeMessagesForAudit($messages);
            }

            if ($this->auditConfig->isIncludeResponse()) {
                $auditEntry['response'] = $response->getMessage()->getContent();
            }

            $this->emitAudit($auditEntry);

            $this->emitStatus($run, Status::COMPLETED, [
                'model' => $response->getModel(),
                'duration_ms' => $durationMs,
                'total_tokens' => $response->getUsage()?->getTotalTokens(),
                'cost' => $response->getCost()?->getTotal(),
                'currency' => $response->getCost()?->getCurrency(),
            ] + ($endedByTool !== null ? ['ended_by_tool' => $endedByTool] : [])
              + ($response->isPaused() ? ['paused' => true] : [])
              + ($response->getFinishReason() === ChatResponse::FINISH_TIME_LIMIT ? ['time_limit' => true] : []));

            // Extract and store facts from the response
            if ($this->memory !== null && $this->rememberStrategy !== null) {
                $facts = $this->rememberStrategy->extract($messages, $response->getMessage()->getContent());

                foreach ($facts as $fact) {
                    $this->memory->remember($fact, ['source' => 'client:'.$this->getName()]);
                }
            }

            return $response;
        } catch (OperationCancelledException $e) {
            // A deliberate cancellation — record it as a cancellation (not a
            // failure) and rethrow so the caller receives OperationCancelledException.
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $this->emitMetric('request.cancelled', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $model),
                ['latency_ms' => $durationMs]
            ));

            $this->emitAudit(array_merge(
                $this->buildBaseAuditEntry($requestId, 'chat', $this->getName(), $model, $options['audit_context'] ?? []),
                [
                    'status' => 'cancelled',
                    'duration_ms' => $durationMs,
                    'tokens' => ['prompt' => null, 'completion' => null, 'total' => null],
                    'error' => null,
                ]
            ));

            $this->emitStatus($run, Status::CANCELLED, [
                'latency_ms' => $durationMs,
            ]);

            throw $e;
        } catch (\Throwable $e) {
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $this->emitMetric('request.failed', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $model),
                [
                    'error_type' => get_class($e),
                    'error_message' => $e->getMessage(),
                    'latency_ms' => $durationMs,
                ]
            ));

            $this->emitAudit(array_merge(
                $this->buildBaseAuditEntry($requestId, 'chat', $this->getName(), $model, $options['audit_context'] ?? []),
                [
                    'status' => 'error',
                    'duration_ms' => $durationMs,
                    'tokens' => ['prompt' => null, 'completion' => null, 'total' => null],
                    'error' => ['type' => get_class($e), 'message' => $e->getMessage()],
                ]
            ));

            $this->emitStatus($run, Status::ERROR, [
                'error' => $e->getMessage(),
                'type' => get_class($e),
            ]);

            throw $e;
        }
    }

    /**
     * Estimates the token count for messages and optionally tools.
     *
     * Uses character-ratio estimation (~4 characters ≈ 1 token).
     * Accuracy is typically within 5-10% of actual token count.
     *
     * ```php
     * $tokens = $provider->countTokens($messages);
     * $tokens = $provider->countTokens($messages, $tools);
     * ```
     *
     * @param Message[] $messages The messages to count.
     * @param ToolInterface[] $tools Optional tools to include in count.
     *
     * @return int Estimated token count.
     */
    public function countTokens(array $messages, array $tools = []): int {
        return $this->tokenEstimator->count($messages, $tools);
    }

    /**
     * Generates vector embeddings for the given text input.
     *
     * If caching is enabled, embeddings are cached since they are deterministic
     * (same input always produces the same vector).
     *
     * @param string|string[] $input A single text string or an array of strings.
     * @param array<string, mixed> $options Additional provider-specific options.
     *
     * @return EmbeddingResponse The embedding response containing vector(s).
     *
     * @throws UnsupportedFeatureException If not supported.
     * @throws ProviderException If the provider returns an error.
     */
    public function embed(string|array $input, array $options = []): EmbeddingResponse {
        $model = $options[ChatOption::MODEL] ?? $this->getConfig('embedding_model', $this->getConfig('model'));
        $requestId = $options[ChatOption::REQUEST_ID] ?? uniqid('req_', true);
        $startTime = microtime(true);

        // Check cache
        $cacheKey = null;
        $shouldCache = $this->cache !== null && $this->cacheConfig->shouldCacheEmbedding();

        if ($shouldCache) {
            $cacheKey = $this->cacheKeyGenerator->forEmbedding(
                $this->getName(),
                $model,
                $input,
                $options
            );

            $cached = $this->cache->get($cacheKey);

            if ($cached !== null) {
                $this->logInfo('Embedding cache hit', [
                    'provider' => $this->getName(),
                    'model' => $model,
                    'cache_key' => $cacheKey,
                ]);

                $this->emitMetric('cache.hit', array_merge(
                    $this->buildBaseMetricData($requestId, $this->getName(), $model),
                    ['key' => $cacheKey]
                ));

                return $cached->getData();
            }

            $this->emitMetric('cache.miss', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $model),
                ['key' => $cacheKey]
            ));
        }

        $this->emitMetric('request.sent', array_merge(
            $this->buildBaseMetricData($requestId, $this->getName(), $model),
            ['endpoint' => 'embeddings', 'method' => 'POST']
        ));

        try {
            $request = $this->buildEmbedRequest($input, $options);
            $httpResponse = $this->sendRequest($request);
            $this->handleErrorResponse($httpResponse);

            $response = $this->parseEmbedResponse($httpResponse);
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $this->emitMetric('request.completed', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $response->getModel()),
                [
                    'status_code' => $httpResponse->getStatusCode(),
                    'latency_ms' => $durationMs,
                    'prompt_tokens' => $response->getUsage()?->getPromptTokens(),
                    'completion_tokens' => null,
                    'total_tokens' => $response->getUsage()?->getPromptTokens(),
                ]
            ));

            // Attach request ID to response
            $response = new EmbeddingResponse(
                $response->getVectors(),
                $response->getModel(),
                $response->getUsage(),
                $requestId
            );

            // Store in cache
            if ($shouldCache && $cacheKey !== null) {
                $this->cache->set(
                    $cacheKey,
                    new CachedResponse($response, 'embedding'),
                    $this->cacheConfig->getEmbeddingTtl()
                );

                $this->logDebug('Embedding response cached', [
                    'cache_key' => $cacheKey,
                    'ttl' => $this->cacheConfig->getEmbeddingTtl(),
                ]);
            }

            $this->emitAudit(array_merge(
                $this->buildBaseAuditEntry($requestId, 'embed', $this->getName(), $response->getModel(), $options['audit_context'] ?? []),
                [
                    'status' => 'success',
                    'duration_ms' => $durationMs,
                    'tokens' => [
                        'prompt' => $response->getUsage()?->getPromptTokens(),
                        'completion' => null,
                        'total' => $response->getUsage()?->getPromptTokens(),
                    ],
                    'error' => null,
                ]
            ));

            return $response;
        } catch (\Throwable $e) {
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $this->emitMetric('request.failed', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $model),
                [
                    'error_type' => get_class($e),
                    'error_message' => $e->getMessage(),
                    'latency_ms' => $durationMs,
                ]
            ));

            $this->emitAudit(array_merge(
                $this->buildBaseAuditEntry($requestId, 'embed', $this->getName(), $model, $options['audit_context'] ?? []),
                [
                    'status' => 'error',
                    'duration_ms' => $durationMs,
                    'tokens' => ['prompt' => null, 'completion' => null, 'total' => null],
                    'error' => ['type' => get_class($e), 'message' => $e->getMessage()],
                ]
            ));

            throw $e;
        }
    }

    /**
     * Enables HTTP connection reuse for improved performance.
     *
     * When enabled, TCP connections are kept alive and reused across multiple
     * requests to the same host. This significantly improves performance in
     * scenarios with sequential requests, such as tool calling loops.
     *
     * Connection reuse avoids the overhead of:
     * - TCP handshake (~1 RTT)
     * - TLS handshake (~2 RTT)
     * - TCP slow start
     *
     * ```php
     * $client->enableConnectionReuse();
     * $response = $client->chat($messages, [
     *     'tools' => $tools,
     *     'auto_execute_tools' => true,
     * ]);
     * ```
     *
     * @param bool $enable True to enable connection reuse, false to disable.
     *
     * @return self Returns the instance for method chaining.
     */
    public function enableConnectionReuse(bool $enable = true): self {
        // Get the innermost CurlHttpClient
        $client = $this->httpClient;

        while ($client instanceof RateLimitAwareHttpClient || $client instanceof RetryableHttpClient) {
            $client = $client->getInner();
        }

        if ($client instanceof CurlHttpClient) {
            $client->enableConnectionReuse($enable);
        }

        return $this;
    }

    /**
     * Enables rate limit header tracking on this provider.
     *
     * Wraps the current HTTP client in a RateLimitAwareHttpClient decorator.
     * After each API call, rate limit headers are parsed and stored. Use
     * {@see getRateLimitStatus()} to read the current status.
     *
     * A warning is logged when remaining capacity drops below the threshold.
     *
     * ```php
     * $provider->enableRateLimitTracking(warningThreshold: 0.1); // warn at <10%
     * $response = $provider->chat($messages);
     * $status = $provider->getRateLimitStatus();
     * echo $status?->getRemainingRequests();
     * ```
     *
     * @param float $warningThreshold Fraction of remaining capacity (0.0–1.0) below
     *        which a warning is logged. Default is 0.1 (10%).
     */
    public function enableRateLimitTracking(float $warningThreshold = 0.1): void {
        $inner = $this->httpClient instanceof RateLimitAwareHttpClient
            ? $this->httpClient->getInner()
            : $this->httpClient;

        $this->httpClient = new RateLimitAwareHttpClient($inner, $warningThreshold, $this->getLogCallback());
    }

    /**
     * Estimates the cost of a chat request before sending it.
     *
     * Returns a cost range (min to max) based on the prompt token count
     * and the configured max_tokens. Requires a PricingConfig to be set.
     *
     * @param Message[] $messages The conversation messages.
     * @param array<string, mixed> $options Options (may contain 'model', 'max_tokens').
     *
     * @return CostEstimate|null The estimate, or null if pricing is not configured
     *         or no pricing is defined for the resolved model.
     */
    public function estimateCost(array $messages, array $options = []): ?CostEstimate {
        if ($this->pricing === null) {
            return null;
        }

        $model = $options[ChatOption::MODEL] ?? $this->getConfig('model', '');

        // Resolve alias
        if ($this->modelAliases !== null && $model !== '') {
            $model = $this->modelAliases->resolve($model, $this->getName());
        }

        if (!$this->pricing->hasModel($model)) {
            return null;
        }

        $inputPrice = $this->pricing->getInputPrice($model);
        $outputPrice = $this->pricing->getOutputPrice($model);
        $maxTokens = $options[ChatOption::MAX_TOKENS] ?? 1024;

        // Estimate prompt tokens using the token estimator
        $promptTokens = $this->tokenEstimator->countMessages($messages);

        // Min cost: prompt only (assume 1 token response)
        $minCost = ($promptTokens / 1_000_000) * $inputPrice
                 + (1 / 1_000_000) * $outputPrice;

        // Max cost: prompt + max_tokens response
        $maxCost = ($promptTokens / 1_000_000) * $inputPrice
                 + ($maxTokens / 1_000_000) * $outputPrice;

        return new CostEstimate(
            $promptTokens,
            $maxTokens,
            $minCost,
            $maxCost,
            $model,
            $this->pricing->getCurrency()
        );
    }

    /**
     * Generates an image from a text prompt.
     *
     * @param ImageRequest $request The image generation request.
     *
     * @return ImageResponse The response containing generated image(s).
     *
     * @throws UnsupportedFeatureException If not supported.
     * @throws ProviderException If the provider returns an error.
     */
    public function generateImage(ImageRequest $request): ImageResponse {
        $requestId = uniqid('req_', true);
        $startTime = microtime(true);
        $model = $this->getConfig('image_model', $this->getConfig('model'));

        $this->emitMetric('request.sent', array_merge(
            $this->buildBaseMetricData($requestId, $this->getName(), $model),
            ['endpoint' => 'images', 'method' => 'POST']
        ));

        try {
            $httpRequest = $this->buildImageRequest($request);
            $httpResponse = $this->sendRequest($httpRequest);
            $this->handleErrorResponse($httpResponse);

            $response = $this->parseImageResponse($httpResponse);
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $this->emitMetric('request.completed', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $response->getModel()),
                [
                    'status_code' => $httpResponse->getStatusCode(),
                    'latency_ms' => $durationMs,
                    'prompt_tokens' => null,
                    'completion_tokens' => null,
                    'total_tokens' => null,
                ]
            ));

            $imageResponse = new ImageResponse($response->getImages(), $response->getModel(), $requestId);

            $this->emitAudit(array_merge(
                $this->buildBaseAuditEntry($requestId, 'generateImage', $this->getName(), $response->getModel()),
                [
                    'status' => 'success',
                    'duration_ms' => $durationMs,
                    'tokens' => ['prompt' => null, 'completion' => null, 'total' => null],
                    'error' => null,
                ]
            ));

            return $imageResponse;
        } catch (\Throwable $e) {
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $this->emitMetric('request.failed', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $model),
                [
                    'error_type' => get_class($e),
                    'error_message' => $e->getMessage(),
                    'latency_ms' => $durationMs,
                ]
            ));

            $this->emitAudit(array_merge(
                $this->buildBaseAuditEntry($requestId, 'generateImage', $this->getName(), $model),
                [
                    'status' => 'error',
                    'duration_ms' => $durationMs,
                    'tokens' => ['prompt' => null, 'completion' => null, 'total' => null],
                    'error' => ['type' => get_class($e), 'message' => $e->getMessage()],
                ]
            ));

            throw $e;
        }
    }

    /**
     * Returns the current cache implementation.
     *
     * @return CacheInterface|null The cache, or null if not set.
     */
    public function getCache(): ?CacheInterface {
        return $this->cache;
    }

    /**
     * Returns the current cache configuration.
     *
     * @return CacheConfig The cache configuration.
     */
    public function getCacheConfig(): CacheConfig {
        return $this->cacheConfig;
    }

    /**
     * Returns a configuration value by key.
     *
     * @param string $key The configuration key.
     * @param mixed $default The default value if the key is not set.
     *
     * @return mixed The configuration value or the default.
     */
    public function getConfig(string $key, mixed $default = null): mixed {
        return $this->config[$key] ?? $default;
    }

    /**
     * Returns a structured snapshot of context window usage.
     *
     * Useful for pre-send warnings and UI gauges. The used token count is
     * estimated from the input messages by default; if a {@see ChatResponse}
     * with usage data is provided, its exact prompt token count is used
     * instead (and {@see ContextUsage::isEstimated()} returns false).
     *
     * The context window ceiling is resolved in order:
     * 1. The explicit $maxTokens argument, if provided.
     * 2. The context window strategy's getMaxTokens(), if a strategy is set
     *    and exposes it.
     * 3. The context window config lookup by the resolved model name.
     * 4. null — usage still reports used tokens; derived values are null.
     *
     * @param Message[] $messages The messages to measure.
     * @param ToolInterface[] $tools Optional tools to include in the count.
     * @param int|null $maxTokens Explicit context window ceiling override.
     * @param ChatResponse|null $response Optional response to source exact
     *                                    prompt tokens from.
     *
     * @return ContextUsage The usage snapshot.
     */
    public function getContextUsage(
        array $messages,
        array $tools = [],
        ?int $maxTokens = null,
        ?ChatResponse $response = null,
    ): ContextUsage {
        $estimated = true;
        $used = $this->tokenEstimator->count($messages, $tools);

        if ($response !== null) {
            $usage = $response->getUsage();

            if ($usage !== null) {
                $used = $usage->getPromptTokens();
                $estimated = false;
            }
        }

        // Resolve the ceiling: explicit → strategy → model config → null.
        $max = $maxTokens;
        $reserved = 0;

        if ($this->contextStrategy !== null) {
            $reserved = $this->contextStrategy->getReservedTokens();

            if ($max === null && method_exists($this->contextStrategy, 'getMaxTokens')) {
                $max = $this->contextStrategy->getMaxTokens();
            }
        }

        // Fall back to the model context window table.
        if ($max === null) {
            $model = $response !== null ? $response->getModel() : $this->getConfig('model', '');

            if ($this->modelAliases !== null && $model !== '') {
                $model = $this->modelAliases->resolve($model, $this->getName());
            }

            if ($model !== '') {
                $max = $this->getContextWindowConfig()->getContextWindow($model);
            }
        }

        return new ContextUsage(
            usedTokens: $used,
            maxTokens: $max,
            reservedTokens: $reserved,
            estimated: $estimated,
        );
    }

    /**
     * Returns the model context window configuration.
     *
     * Lazily initialized with the built-in default table on first access,
     * so callers always receive a usable instance.
     *
     * @return ContextWindowConfig The context window config.
     */
    public function getContextWindowConfig(): ContextWindowConfig {
        if ($this->contextWindowConfig === null) {
            $this->contextWindowConfig = new ContextWindowConfig();
        }

        return $this->contextWindowConfig;
    }

    /**
     * Returns the current context window strategy.
     *
     * @return ContextWindowStrategyInterface|null The strategy, or null if not set.
     */
    public function getContextWindowStrategy(): ?ContextWindowStrategyInterface {
        return $this->contextStrategy;
    }

    /**
     * Returns the HTTP client used for making API requests.
     *
     * @return HttpClientInterface The HTTP client instance.
     */
    public function getHttpClient(): HttpClientInterface {
        return $this->httpClient;
    }

    /**
     * Returns the agent memory used for persistent knowledge.
     */
    public function getMemory(): ?AgentMemory {
        return $this->memory;
    }

    /**
     * Returns the model alias registry.
     *
     * @return ModelAliases|null The alias registry, or null if not set.
     */
    public function getModelAliases(): ?ModelAliases {
        return $this->modelAliases;
    }

    /**
     * Returns the pricing configuration.
     *
     * @return PricingConfig|null The pricing config, or null if not set.
     */
    public function getPricing(): ?PricingConfig {
        return $this->pricing;
    }

    /**
     * Returns the last known rate limit status from the most recent API response.
     *
     * Returns null if rate limit tracking is not enabled, no requests have been
     * made yet, or the provider does not include rate limit headers in responses.
     *
     * @return RateLimitStatus|null The current rate limit status.
     */
    public function getRateLimitStatus(): ?RateLimitStatus {
        if ($this->httpClient instanceof RateLimitAwareHttpClient) {
            return $this->httpClient->getLastStatus();
        }

        return null;
    }

    /**
     * Returns the estimated remaining tokens available for completion.
     *
     * Requires a context window strategy to be set.
     *
     * @param Message[] $messages The messages to count.
     * @param ToolInterface[] $tools Optional tools to include in count.
     *
     * @return int|null Remaining tokens, or null if no strategy is set.
     */
    public function getRemainingTokens(array $messages, array $tools = []): ?int {
        if ($this->contextStrategy === null) {
            return null;
        }

        $used = $this->tokenEstimator->count($messages, $tools);
        $reserved = $this->contextStrategy->getReservedTokens();

        // Get max tokens from strategy if it has a getter
        if (method_exists($this->contextStrategy, 'getMaxTokens')) {
            $max = $this->contextStrategy->getMaxTokens();

            return max(0, $max - $reserved - $used);
        }

        return null;
    }

    /**
     * Returns the remember strategy used for extracting facts from conversations.
     */
    public function getRememberStrategy(): ?RememberStrategyInterface {
        return $this->rememberStrategy;
    }

    /**
     * Returns the current status emitter.
     *
     * @return StatusEmitterInterface The current emitter.
     */
    public function getStatusEmitter(): StatusEmitterInterface {
        return $this->statusEmitter;
    }

    /**
     * Returns the temperature strategy used for automatic temperature selection.
     *
     * @return TemperatureStrategyInterface|null The strategy, or null if none set.
     */
    public function getTemperatureStrategy(): ?TemperatureStrategyInterface {
        return $this->temperatureStrategy;
    }

    /**
     * Resumes a paused run with the user's answers (ADR-0066).
     *
     * The same as calling {@see chat()} with no messages and the state and answers
     * in {@see ChatOption::RESUME} and {@see ChatOption::RESUME_ANSWER}. The options
     * of this call apply to the rest of the run. They need
     * {@see ChatOption::AUTO_EXECUTE_TOOLS} and the tools of the paused run in
     * {@see ChatOption::TOOLS}.
     *
     * ```php
     * $response = $client->chat($messages, $options);
     *
     * if ($response->isPaused()) {
     *     $store->save($response->getPausedRun()->toArray());
     *     // ... later, with the user's answer:
     *     $response = $client->resume(PausedRun::fromArray($store->load()), 'yes', $options);
     * }
     * ```
     *
     * @param PausedRun $state The state of the paused run.
     * @param string|array<string, string> $answer The answer, when one question is
     *        pending, or a map from tool call id to answer.
     * @param array<string, mixed> $options The chat options of the rest of the run.
     *
     * @return ChatResponse The response. It is paused again when a tool asks again.
     *
     * @throws InvalidConfigException If the options cannot resume a run.
     * @throws ResumeStateException If the answers do not fit the
     *         questions, or a tool of the paused run is not in the options.
     */
    public function resume(PausedRun $state, string|array $answer, array $options = []): ChatResponse {
        return $this->chat([], [ChatOption::RESUME => $state, ChatOption::RESUME_ANSWER => $answer] + $options);
    }

    /**
     * Sets the cache implementation for storing responses.
     *
     * When a cache is set, responses from chat() and embed() calls will be
     * stored and retrieved based on the cache configuration.
     *
     * ```php
     * $provider->setCache(new InMemoryCache());
     * $provider->setCacheConfig(new CacheConfig(defaultTtl: 3600));
     * ```
     *
     * @param CacheInterface|null $cache The cache implementation, or null to disable.
     */
    public function setCache(?CacheInterface $cache): void {
        $this->cache = $cache;

        if ($cache !== null && !$this->cacheConfig->isEnabled()) {
            $this->cacheConfig = new CacheConfig(enabled: true);
        }
    }

    /**
     * Sets the cache configuration.
     *
     * Controls TTL values and which requests should be cached based on
     * parameters like temperature.
     *
     * ```php
     * $provider->setCacheConfig(new CacheConfig(
     *     enabled: true,
     *     defaultTtl: 3600,
     *     embeddingTtl: 86400,
     *     skipCacheAboveTemperature: 0.0, // Only cache temperature=0
     * ));
     * ```
     *
     * @param CacheConfig $config The cache configuration.
     */
    public function setCacheConfig(CacheConfig $config): void {
        $this->cacheConfig = $config;
    }

    /**
     * Sets the model context window configuration.
     *
     * Used by {@see getContextUsage()} to infer the context window ceiling
     * from the model name when no explicit value or strategy provides one.
     *
     * @param ContextWindowConfig|null $config The config, or null to reset to
     *        the built-in defaults on next access.
     */
    public function setContextWindowConfig(?ContextWindowConfig $config): void {
        $this->contextWindowConfig = $config;
    }

    /**
     * Sets the context window management strategy.
     *
     * When set, messages are automatically truncated to fit within the
     * configured token limit before being sent to the AI provider.
     *
     * ```php
     * $provider->setContextWindowStrategy(new SlidingWindowStrategy(
     *     maxTokens: 128000,
     *     reserveForCompletion: 4096,
     *     preserveSystemMessage: true,
     * ));
     * ```
     *
     * @param ContextWindowStrategyInterface|null $strategy The strategy, or null to disable.
     */
    public function setContextWindowStrategy(?ContextWindowStrategyInterface $strategy): void {
        $this->contextStrategy = $strategy;
    }

    /**
     * Sets the HTTP client used for making API requests.
     *
     * @param HttpClientInterface $client The HTTP client to use.
     */
    public function setHttpClient(HttpClientInterface $client): void {
        $this->httpClient = $client;
    }

    /**
     * Sets the agent memory for persistent knowledge.
     * When set, relevant memories are recalled and injected into chat requests,
     * and new facts are extracted after responses using the remember strategy.
     */
    public function setMemory(?AgentMemory $memory): void {
        $this->memory = $memory;
    }

    /**
     * Sets the model alias registry for this provider.
     *
     * When set, logical alias names (e.g., 'fast', 'smart') passed via
     * the 'model' option are resolved to provider-specific model IDs
     * before the request is sent.
     *
     * @param ModelAliases|null $aliases The alias registry,
     *        or null to disable alias resolution.
     */
    public function setModelAliases(?ModelAliases $aliases): void {
        $this->modelAliases = $aliases;
    }

    /**
     * Sets the pricing configuration for cost calculation.
     *
     * When set, each ChatResponse will include a CostResult calculated from
     * the actual token usage and the configured prices.
     *
     * @param PricingConfig|null $pricing The pricing config,
     *        or null to disable cost calculation.
     */
    public function setPricing(?PricingConfig $pricing): void {
        $this->pricing = $pricing;
    }

    /**
     * Configures PII redaction for logs and metrics.
     *
     * When set, sensitive data is redacted before reaching log and metrics
     * callbacks. API keys and Bearer tokens are always redacted regardless
     * of configuration.
     *
     * ```php
     * $provider->setRedactionConfig(new RedactionConfig(
     *     redactRequestBodies: true,
     *     redactResponseBodies: false,
     *     disabledRules: ['phone'],
     *     customRules: [
     *         new RedactionRule('ssn', '/\b\d{3}-\d{2}-\d{4}\b/', '[SSN]'),
     *     ],
     * ));
     * ```
     *
     * @param RedactionConfig|null $config The redaction config, or null to disable.
     */
    public function setRedactionConfig(?RedactionConfig $config): void {
        $service = $config !== null ? new RedactionService($config) : null;
        $this->setLogRedactionService($service);
        $this->setMetricsRedactionService($service);
        $this->setAuditRedactionService($service);
    }

    /**
     * Sets the remember strategy for automatic fact extraction.
     * Works in conjunction with agent memory to store facts after each chat response.
     */
    public function setRememberStrategy(?RememberStrategyInterface $strategy): void {
        $this->rememberStrategy = $strategy;
    }

    /**
     * Configures automatic retry with exponential backoff for failed requests.
     *
     * Wraps the current HTTP client in a RetryableHttpClient decorator. Must
     * be called after setHttpClient() if a custom client is used.
     *
     * ```php
     * $provider->setRetryConfig(new RetryConfig(
     *     maxRetries: 3,
     *     initialDelayMs: 1000,
     *     backoffMultiplier: 2.0,
     * ));
     * ```
     *
     * @param RetryConfig $config Retry configuration.
     */
    public function setRetryConfig(RetryConfig $config): void {
        $inner = $this->httpClient instanceof RetryableHttpClient
            ? $this->httpClient->getInner()
            : $this->httpClient;

        $this->httpClient = new RetryableHttpClient($inner, $config, $this->getLogCallback());
    }

    /**
     * Sets the status emitter for real-time progress tracking.
     *
     * The emitter receives events during chat() calls such as tool executions,
     * cache hits, and request lifecycle events. Use this to show progress
     * indicators in your frontend via SSE, WebSocket, or logging.
     *
     * ```php
     * // SSE streaming
     * $client->setStatusEmitter(new SSEStatusEmitter());
     *
     * // Custom callback
     * $client->setStatusEmitter(new CallbackStatusEmitter(function($status, $ctx) {
     *     echo "[{$status}] " . json_encode($ctx) . "\n";
     * }));
     * ```
     *
     * @param StatusEmitterInterface $emitter The emitter to use.
     *
     * @return self Returns the instance for method chaining.
     */
    public function setStatusEmitter(StatusEmitterInterface $emitter): self {
        $this->statusEmitter = $emitter;

        return $this;
    }

    /**
     * Sets the temperature strategy for automatic temperature selection.
     *
     * When set, the strategy determines temperature automatically for chat
     * requests that do not explicitly specify a temperature in options.
     *
     * @param TemperatureStrategyInterface|null $strategy The strategy to use, or null to disable.
     */
    public function setTemperatureStrategy(?TemperatureStrategyInterface $strategy): void {
        $this->temperatureStrategy = $strategy;
    }

    /**
     * Sends a chat completion request with streaming response.
     *
     * If a context window strategy is set, messages are automatically truncated
     * to fit within the configured token limit.
     *
     * In the tool loop, a tool that asks the user a question pauses the stream:
     * $onComplete receives the paused response ({@see ChatResponse::isPaused()})
     * and no tokens of that turn are streamed. {@see ChatOption::RESUME} and
     * {@see ChatOption::RESUME_ANSWER} resume a paused run and stream the rest,
     * with the same checks as {@see resume()} (ADR-0066).
     *
     * @param Message[] $messages An array of messages forming the conversation.
     * @param callable $onToken Callback invoked for each token received.
     *        Signature: function(string $token): void
     * @param callable|null $onComplete Optional callback when streaming completes.
     *        Signature: function(ChatResponse $response): void
     * @param callable|null $onError Optional callback on stream error.
     *        Signature: function(StreamingException $e): void
     * @param array<string, mixed> $options Additional provider-specific options.
     *
     * @throws AuthenticationException If credentials are invalid.
     * @throws RateLimitException If the rate limit is exceeded.
     * @throws ProviderException If the provider returns an error.
     * @throws ContextOverflowException If using NoTruncationStrategy
     *         and context exceeds the limit.
     */
    public function streamChat(
        array $messages,
        callable $onToken,
        ?callable $onComplete = null,
        ?callable $onError = null,
        array $options = []
    ): void {
        $model = $options[ChatOption::MODEL] ?? $this->getConfig('model');

        // Resolve model alias if registry is set
        if ($this->modelAliases !== null && $model !== null) {
            $model = $this->modelAliases->resolve($model, $this->getName());
            $options[ChatOption::MODEL] = $model;
        }

        // Options the configuration says this model must not receive (ADR-0065).
        $options = $this->applyDropOptions($options, $model);

        $tools = $options[ChatOption::TOOLS] ?? [];
        $requestId = $options[ChatOption::REQUEST_ID] ?? uniqid('req_', true);
        $startTime = microtime(true);
        $tokenCount = 0;

        // Resuming a paused run (ADR-0066): every check runs before the stream
        // starts. The tool loop continues with the answered iteration.
        $resumeFrom = $this->resolveResume($messages, $options);
        $answers = [];

        if ($resumeFrom !== null) {
            $answers = $this->checkResumable($resumeFrom, $options, $tools);
            $messages = array_slice($resumeFrom->getMessages(), 0, -1);
        }

        // Resolve the run once, so its limits are checked before anything is sent
        // and the streaming tool loop uses the same run.
        $options[ChatOption::RUN_CONTEXT] = $resumeFrom !== null
            ? $this->resumeRunContext($resumeFrom, $answers, $model, $options)
            : $this->resolveRunContext($options);

        // Apply context window strategy if set. A resumed run applies it in the
        // tool loop, once the answers are part of the conversation.
        if ($resumeFrom === null) {
            $messages = $this->applyContextStrategy($messages, $tools);
        }

        $this->logInfo('Stream chat request started', [
            'provider' => $this->getName(),
            'model' => $model,
            'message_count' => count($messages),
        ]);

        $this->emitMetric('stream.started', $this->buildBaseMetricData($requestId, $this->getName(), $model));

        // Wrap onToken to count tokens and accumulate partial text (used to
        // build the partial ChatResponse if the stream is cancelled).
        $accumulatedText = '';
        $wrappedOnToken = function (string $token) use ($onToken, &$tokenCount, &$accumulatedText): void
        {
            $tokenCount++;
            $accumulatedText .= $token;
            $onToken($token);
        };

        // Wrap onComplete to emit stream.completed + audit entry
        $wrappedOnComplete = function ($response) use ($onComplete, $requestId, $startTime, &$tokenCount, $messages, $options): void
        {
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $this->emitMetric('stream.completed', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $response?->getModel()),
                ['duration_ms' => $durationMs, 'tokens' => $tokenCount]
            ));

            $auditEntry = array_merge(
                $this->buildBaseAuditEntry(
                    $requestId,
                    'streamChat',
                    $this->getName(),
                    $response?->getModel(),
                    $options['audit_context'] ?? []
                ),
                [
                    'status' => 'success',
                    'duration_ms' => $durationMs,
                    'tokens' => ['prompt' => null, 'completion' => $tokenCount, 'total' => $tokenCount],
                    'error' => null,
                ]
            );

            if ($this->auditConfig->isIncludeMessages()) {
                $auditEntry['messages'] = $this->serializeMessagesForAudit($messages);
            }

            if ($this->auditConfig->isIncludeResponse() && $response !== null) {
                $auditEntry['response'] = $response->getMessage()->getContent();
            }

            $this->emitAudit($auditEntry);

            if ($onComplete !== null) {
                $onComplete($response);
            }
        };

        // Wrap onError to emit stream.error + audit entry
        $wrappedOnError = function ($e) use ($onError, $requestId, $startTime, $model, $options): void
        {
            $durationMs = (int) ((microtime(true) - $startTime) * 1000);

            $this->emitMetric('stream.error', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), null),
                ['error' => $e->getMessage()]
            ));

            $this->emitAudit(array_merge(
                $this->buildBaseAuditEntry($requestId, 'streamChat', $this->getName(), $model, $options['audit_context'] ?? []),
                [
                    'status' => 'error',
                    'duration_ms' => $durationMs,
                    'tokens' => ['prompt' => null, 'completion' => null, 'total' => null],
                    'error' => ['type' => get_class($e), 'message' => $e->getMessage()],
                ]
            ));

            if ($onError !== null) {
                $onError($e);
            }
        };

        $request = $this->buildStreamChatRequest($messages, $options);
        $request = $request->withCancellationToken($this->cancellationFrom($options));

        try {
            if (($options[ChatOption::AUTO_EXECUTE_TOOLS] ?? false) && count($tools) > 0) {
                $this->streamToolLoop(
                    $messages,
                    $options,
                    $model,
                    $tools,
                    $wrappedOnToken,
                    $wrappedOnComplete,
                    $wrappedOnError,
                    $resumeFrom,
                    $answers
                );
            } else {
                $retried = false;
                $this->sendStreamChatRequest(
                    $request,
                    fn (array $retryOptions): HttpRequest => $this->buildStreamChatRequest($messages, $retryOptions)
                        ->withCancellationToken($this->cancellationFrom($retryOptions)),
                    $options,
                    $model,
                    null,
                    $retried,
                    $wrappedOnToken,
                    $wrappedOnComplete,
                    $wrappedOnError
                );
            }
        } catch (HttpErrorResponseException $e) {
            // The provider answered with an error status. Map it like chat() does,
            // so a refused request is not mistaken for an empty answer (#231).
            $error = $this->mapStreamingErrorResponse($e, $model);

            // onError's contract is a StreamingException, so the mapped error is
            // its previous exception. Without onError the mapped error is thrown.
            $wrappedOnError(new StreamingException($error->getMessage(), $error->getCode(), $error));

            if ($onError === null) {
                throw $error;
            }
        } catch (OperationCancelledException $e) {
            // On cancellation, surface the accumulated partial response via the
            // ON_CANCEL callback instead of onComplete/onError.
            $partial = new ChatResponse(
                new Message('assistant', $accumulatedText),
                $model ?? '',
                new Usage(0, $tokenCount),
                'cancelled',
                $requestId
            );

            $this->emitMetric('stream.cancelled', array_merge(
                $this->buildBaseMetricData($requestId, $this->getName(), $model),
                ['tokens' => $tokenCount]
            ));

            $onCancel = $options[ChatOption::ON_CANCEL] ?? null;

            if (is_callable($onCancel)) {
                $onCancel($partial);
            }
        }
    }

    /**
     * Drives the streaming auto-execute tool loop (ADR-0060).
     *
     * Streams one turn at a time. When a turn ends with tool calls, the tools
     * are executed (via the shared {@see AbstractClient::executeTools()}),
     * their results appended to the conversation, and the next turn streamed —
     * bounded by {@see ChatOption::MAX_TOOL_ITERATIONS}. The loop ends when a
     * turn produces no tool calls (the final answer) or the cap is reached.
     *
     * Each streamed turn's tokens are buffered; a tool-call turn's tokens are
     * discarded (precursor text, not the answer), and only the final
     * (tool-call-free) turn's tokens are flushed to $onToken, in order. Only
     * the final turn's response is passed to $onComplete.
     *
     * @param Message[] $messages The conversation so far (already context-trimmed).
     * @param array<string, mixed> $options The streaming options.
     * @param string|null $model The resolved model id.
     * @param ToolInterface[] $tools The registered tools.
     * @param callable $onToken Per-token callback (already wrapped).
     * @param callable $onComplete Completion callback (already wrapped).
     * @param callable $onError Error callback (already wrapped).
     * @param PausedRun|null $resumeFrom The paused run this call resumes, if any.
     *        Its answered iteration is handled before the first request.
     * @param array<string, string> $answers The answers by tool call id.
     */
    private function streamToolLoop(
        array $messages,
        array $options,
        ?string $model,
        array $tools,
        callable $onToken,
        callable $onComplete,
        callable $onError,
        ?PausedRun $resumeFrom = null,
        array $answers = []
    ): void {
        if (!$this->supportsStreamingToolCalls()) {
            // The provider's streaming path cannot surface tool calls, so an
            // auto-execute streaming loop would silently never progress. Fail
            // loudly instead (ADR-0060).
            throw new UnsupportedFeatureException(
                'streaming_tool_calls',
                $this->getName(),
                sprintf(
                    "The '%s' provider's streaming path cannot surface tool calls; "
                    .'use non-streaming chat() for auto-executed tools, or a streaming-capable provider/model.',
                    $this->getName()
                )
            );
        }

        $maxIterations = $options[ChatOption::MAX_TOOL_ITERATIONS] ?? 10;
        $parallelTools = $options[ChatOption::PARALLEL_TOOL_EXECUTION] ?? true;
        $cancellationToken = $this->cancellationFrom($options);
        $run = $this->resolveRunContext($options);
        $iteration = 0;
        // At most one retry without a refused sampling hint per call (ADR-0065).
        $retried = false;

        // Usage of the tool-call turns that came before the response handed to
        // the caller. The final response is added to it on completion, so the
        // caller sees the usage of every request of the loop (issue #216).
        $earlierUsages = [];
        $onFinalComplete = $onComplete;
        $onComplete = function ($response) use (&$earlierUsages, $onFinalComplete, $run): void
        {
            $nestedRuns = $this->nestedRunsOf($run);

            if ($response instanceof ChatResponse && (count($earlierUsages) > 0 || count($nestedRuns) > 0)) {
                $response = new ChatResponse(
                    $response->getMessage(),
                    $response->getModel(),
                    Usage::sum([...$earlierUsages, $response->getUsage()]),
                    $response->getFinishReason(),
                    $response->getRequestId(),
                    $nestedRuns,
                    $response->getPausedRun()
                );
            }

            $onFinalComplete($response);
        };

        // Adds the results of one iteration to the conversation. Returns true when
        // they end the run: a tool asked the user (ADR-0066), or every tool gave
        // the final answer, which is streamed as one chunk.
        $addResults = function (array $toolResults, string $turnModel) use (&$messages, &$iteration, &$earlierUsages, $model, $run, $onToken, $onComplete): bool
        {
            $pausedRun = $this->pauseRun($toolResults, $messages, $iteration, $model, $run, $earlierUsages);

            if ($pausedRun !== null) {
                // No usage of its own: the usage of the turns so far is added on completion.
                $onComplete(new ChatResponse(new Message(Role::ASSISTANT, ''), $turnModel, null, ChatResponse::FINISH_PAUSED, null, [], $pausedRun));

                return true;
            }

            foreach ($toolResults as $toolCallId => $result) {
                $messages[] = new Message(
                    Role::TOOL,
                    '',
                    [],
                    new ToolResult($toolCallId, $result['output'], $result['name'], $result['parts'])
                );
            }

            $finalResponse = $this->finalToolResponse($toolResults, $turnModel);

            if ($finalResponse !== null) {
                $onToken($finalResponse->getMessage()->getContent());
                $onComplete($finalResponse);

                return true;
            }

            return false;
        };

        // The last turn that called tools: the text of a run cut short by the time
        // budget is the text of that turn.
        $lastTurn = null;

        if ($resumeFrom !== null) {
            // The iteration that paused, now with the answers. The count, the usage
            // and the conversation continue from the paused run.
            $iteration = $resumeFrom->getIteration();
            $earlierUsages = [$resumeFrom->getUsage()];
            $asked = $resumeFrom->getMessages()[count($resumeFrom->getMessages()) - 1];
            $lastTurn = new ChatResponse($asked, $resumeFrom->getModel());
            $messages[] = $asked;
            $toolResults = $this->resumedToolResults($resumeFrom, $answers, $tools, $asked->getToolCalls(), $parallelTools, $messages, $run);

            if ($addResults($toolResults, $resumeFrom->getModel())) {
                return;
            }

            if ($this->contextStrategy !== null) {
                $this->emitStatus($run, Status::TRUNCATING_CONTEXT, ['iteration' => $iteration]);
            }
            $messages = $this->applyContextStrategy($messages, $tools);
        }

        while (true) {
            $cancellationToken?->throwIfCancelled();

            // A spent time budget starts no new request (ADR-0067).
            if ($run->getStats()->isTimeSpent()) {
                $this->reportTimeLimit($run);
                $this->streamAfterTimeLimit($lastTurn, $messages, $options, $model, $cancellationToken, $run, $retried, $onToken, $onComplete);

                return;
            }

            // Capture this turn's final response without forwarding it to the
            // outer onComplete yet (the loop decides whether this is the final
            // turn or a tool-call turn to continue from). Tokens are buffered
            // per turn: a turn that ends in tool calls is a precursor, not the
            // answer, so its tokens are discarded; only the final (tool-call-
            // free) turn's tokens are flushed to the caller's onToken. The
            // provider still emits text deltas during a tool-call turn (e.g.
            // "let me check…"), and we cannot know mid-stream whether tool
            // calls will follow, so the decision is made at turn end.
            $turnResponse = null;
            $bufferedTokens = [];
            $request = $this->buildStreamChatRequest($messages, $options)
                ->withCancellationToken($cancellationToken);

            $this->emitStatus($run, Status::SENDING_REQUEST, [
                'model' => $model,
                'iteration' => $iteration,
            ]);

            $this->sendStreamChatRequest(
                $request,
                fn (array $retryOptions): HttpRequest => $this->buildStreamChatRequest($messages, $retryOptions)
                    ->withCancellationToken($cancellationToken),
                $options,
                $model,
                $run,
                $retried,
                function (string $token) use (&$bufferedTokens): void {
                    $bufferedTokens[] = $token;
                },
                function ($response) use (&$turnResponse): void {
                    $turnResponse = $response;
                },
                $onError
            );
            $run->getTrace()->recordRequest();

            $isFinalTurn = !$turnResponse instanceof ChatResponse || !$turnResponse->hasToolCalls();

            // Flush the final answer's tokens (in order) to the caller. A
            // tool-call turn's buffered tokens are intentionally dropped.
            if ($isFinalTurn) {
                foreach ($bufferedTokens as $token) {
                    $onToken($token);
                }

                $onComplete($turnResponse);

                return;
            }

            // Tool-call turn. If the iteration budget is exhausted, optionally
            // run a final tools-off synthesis turn (ADR-0059 streaming half) so
            // the model answers in text; its tokens DO stream to the caller.
            if ($iteration >= $maxIterations) {
                if ($options[ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS] ?? false) {
                    $earlierUsages[] = $turnResponse->getUsage();
                    $this->streamFinalSynthesis($messages, $options, $model, $cancellationToken, $run, $retried, $onToken, $onComplete, $onError);

                    return;
                }

                $onComplete($turnResponse);

                return;
            }

            $cancellationToken?->throwIfCancelled();

            $iteration++;
            $earlierUsages[] = $turnResponse->getUsage();
            $messages[] = $turnResponse->getMessage();
            $lastTurn = $turnResponse;

            $toolResults = $this->executeTools(
                $tools,
                $turnResponse->getMessage()->getToolCalls(),
                $parallelTools,
                $messages,
                $run
            );

            if ($addResults($toolResults, $turnResponse->getModel())) {
                return;
            }
        }
    }

    /**
     * Sends a chat request and raises its error, retrying once without a refused
     * sampling hint when the call asks for it (ChatOption::RETRY_WITHOUT_REFUSED_HINTS).
     *
     * A dropped hint is removed from $options, so later requests of the call do
     * not send it either.
     *
     * @param HttpRequest $request The request to send first.
     * @param callable $rebuild Builds a whole request from options: function (array $options): HttpRequest.
     * @param array<string, mixed> $options The options of the call.
     * @param string|null $model The model of the call.
     * @param RunContext $run The run, whose trace counts every request sent.
     * @param bool $retried Whether the call already retried. Set to true when this request retries.
     *
     * @return array{0: HttpRequest, 1: HttpResponse} The request that was answered, and its response.
     *
     * @throws AiException The provider's error, when the request fails and is not retried.
     */
    private function sendChatRequest(HttpRequest $request, callable $rebuild, array &$options, ?string $model, RunContext $run, bool &$retried): array {
        $httpResponse = $this->sendRequest($request);
        $run->getTrace()->recordRequest();

        try {
            $this->raiseForChatResponse($httpResponse, $model);
        } catch (UnsupportedParameterException $e) {
            $hint = $this->droppableHint($e, $options, $retried);

            if ($hint === null) {
                throw $e;
            }

            $retried = true;
            $this->dropRefusedHint($options, $hint, $e, $model);
            $request = $rebuild($options);
            $httpResponse = $this->sendRequest($request);
            $run->getTrace()->recordRequest();
            $this->raiseForChatResponse($httpResponse, $model);
        }

        return [$request, $httpResponse];
    }

    /**
     * Streams a chat request, retrying once without a refused sampling hint when
     * the call asks for it (ChatOption::RETRY_WITHOUT_REFUSED_HINTS).
     *
     * A refusal arrives before any token, so nothing is streamed twice. A dropped
     * hint is removed from $options, so later turns of the call do not send it.
     * Errors that are not retried are rethrown unchanged for streamChat() to report.
     *
     * @param HttpRequest $request The request to send first.
     * @param callable $rebuild Builds a whole request from options: function (array $options): HttpRequest.
     * @param array<string, mixed> $options The options of the call.
     * @param string|null $model The model of the call.
     * @param RunContext|null $run The run whose trace counts a refused request, if any.
     * @param bool $retried Whether the call already retried. Set to true when this request retries.
     * @param callable $onToken Per-token callback.
     * @param callable $onComplete Completion callback.
     * @param callable $onError Error callback.
     *
     * @throws HttpErrorResponseException When the request fails and is not retried.
     */
    private function sendStreamChatRequest(
        HttpRequest $request,
        callable $rebuild,
        array &$options,
        ?string $model,
        ?RunContext $run,
        bool &$retried,
        callable $onToken,
        callable $onComplete,
        callable $onError
    ): void {
        try {
            $this->doStreamChat($request, $onToken, $onComplete, $onError);
        } catch (HttpErrorResponseException $e) {
            $refusal = $this->mapStreamingErrorResponse($e, $model);
            $hint = $refusal instanceof UnsupportedParameterException ? $this->droppableHint($refusal, $options, $retried) : null;

            if ($hint === null) {
                throw $e;
            }

            $run?->getTrace()->recordRequest();
            $retried = true;
            $this->dropRefusedHint($options, $hint, $refusal, $model);
            $this->doStreamChat($rebuild($options), $onToken, $onComplete, $onError);
        }
    }

    /**
     * Ends a streaming tool loop that stopped because the time budget was spent (ADR-0067).
     *
     * The top-level run streams one more turn without tools, which can end after
     * the budget by that request. If it fails, or in a nested run, the response is
     * the text of the last turn that called tools, streamed as one chunk unless
     * tokens were already streamed. A failure of the final request is logged, not
     * reported to onError. A cancellation is never swallowed.
     *
     * @param ChatResponse|null $lastTurn The last turn that called tools, or null.
     * @param Message[] $messages The conversation, ending with the tool results.
     * @param array<string, mixed> $options The streaming options.
     * @param string|null $model The resolved model id.
     * @param CancellationToken|null $cancellationToken The token of the call.
     * @param RunContext $run The run.
     * @param bool $retried Whether the call already retried without a refused hint.
     * @param callable $onToken Per-token callback (already wrapped).
     * @param callable $onComplete Completion callback (already wrapped).
     */
    private function streamAfterTimeLimit(
        ?ChatResponse $lastTurn,
        array $messages,
        array $options,
        ?string $model,
        ?CancellationToken $cancellationToken,
        RunContext $run,
        bool &$retried,
        callable $onToken,
        callable $onComplete
    ): void {
        $streamed = false;

        if ($run->getDepth() === 0) {
            $error = null;

            try {
                $this->streamFinalSynthesis(
                    $messages,
                    $options,
                    $model,
                    $cancellationToken,
                    $run,
                    $retried,
                    function (string $token) use ($onToken, &$streamed): void {
                        $streamed = true;
                        $onToken($token);
                    },
                    function ($response) use ($onComplete): void {
                        $onComplete(new ChatResponse(
                            $response->getMessage(),
                            $response->getModel(),
                            $response->getUsage(),
                            ChatResponse::FINISH_TIME_LIMIT
                        ));
                    },
                    function ($e) use (&$error): void {
                        $error = $e;
                    }
                );
            } catch (OperationCancelledException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $error = $e;
            }

            if ($error === null) {
                return;
            }

            $this->logWarning('The final request after the time limit failed, returning the text so far', [
                'provider' => $this->getName(),
                'model' => $model,
                'error' => $error->getMessage(),
            ]);
        }

        $text = $lastTurn?->getMessage()->getContent() ?? '';

        if (!$streamed && $text !== '') {
            $onToken($text);
        }

        // No usage of its own: the usage of the turns so far is added on completion.
        $onComplete(new ChatResponse(new Message(Role::ASSISTANT, $text), $lastTurn?->getModel() ?? (string) $model, null, ChatResponse::FINISH_TIME_LIMIT));
    }

    /**
     * Runs the streaming final synthesis pass (ADR-0059 streaming half).
     *
     * Issues one tools-off streaming turn so the model produces a text answer
     * after the streaming tool loop exhausted its iteration budget. Unlike the
     * intermediate tool-call turns, this turn's tokens ARE streamed to the
     * caller's $onToken, and its response is passed to $onComplete. Emits a
     * FINAL_SYNTHESIS status event.
     *
     * @param Message[] $messages The conversation up to the last completed tool round.
     * @param array<string, mixed> $options The original streaming options.
     * @param string|null $model The resolved model id.
     * @param CancellationToken|null $cancellationToken The request's token, if any.
     * @param RunContext $run The run the synthesis turn belongs to.
     * @param bool $retried Whether the call already retried without a refused hint.
     * @param callable $onToken Per-token callback (already wrapped).
     * @param callable $onComplete Completion callback (already wrapped).
     * @param callable $onError Error callback (already wrapped).
     */
    private function streamFinalSynthesis(
        array $messages,
        array $options,
        ?string $model,
        ?CancellationToken $cancellationToken,
        RunContext $run,
        bool &$retried,
        callable $onToken,
        callable $onComplete,
        callable $onError
    ): void {
        $cancellationToken?->throwIfCancelled();

        $synthMessages = $this->synthesisMessages($messages, $options);
        $synthOptions = $this->synthesisOptions($options);

        $this->emitStatus($run, Status::FINAL_SYNTHESIS, ['model' => $model]);
        $this->logInfo('Final synthesis pass (streaming tool loop hit iteration cap)', [
            'provider' => $this->getName(),
            'model' => $model,
        ]);

        $request = $this->buildStreamChatRequest($synthMessages, $synthOptions)
            ->withCancellationToken($cancellationToken);

        $this->sendStreamChatRequest(
            $request,
            fn (array $retryOptions): HttpRequest => $this->buildStreamChatRequest($synthMessages, $retryOptions)
                ->withCancellationToken($cancellationToken),
            $synthOptions,
            $model,
            $run,
            $retried,
            $onToken,
            $onComplete,
            $onError
        );
        $run->getTrace()->recordRequest();
    }

    /**
     * Applies the context window strategy to truncate messages if needed.
     *
     * @param Message[] $messages The original messages.
     * @param ToolInterface[] $tools The tools being used.
     *
     * @return Message[] The potentially truncated messages.
     */
    private function applyContextStrategy(array $messages, array $tools): array {
        if ($this->contextStrategy === null) {
            return $messages;
        }

        $originalCount = count($messages);
        $originalTokens = $this->tokenEstimator->count($messages, $tools);

        $truncated = $this->contextStrategy->truncate($messages, 0, $tools);

        $newCount = count($truncated);

        if ($newCount < $originalCount) {
            $removedCount = $originalCount - $newCount;
            $newTokens = $this->tokenEstimator->count($truncated, $tools);
            $removedTokens = $originalTokens - $newTokens;

            $this->logWarning('Context window truncation applied', [
                'original_messages' => $originalCount,
                'truncated_messages' => $newCount,
                'removed_messages' => $removedCount,
                'original_tokens' => $originalTokens,
                'new_tokens' => $newTokens,
                'removed_tokens' => $removedTokens,
            ]);
        }

        return $truncated;
    }

    /**
     * Removes the chat options the client configuration says the model must not receive.
     *
     * The options are removed once, before the first request is built, so every
     * request of the call (tool-loop iterations and the final synthesis included)
     * is sent without them. A debug line names the removed options.
     *
     * @param array<string, mixed> $options The chat options of the call.
     * @param string|null $model The model the call uses, after aliases are resolved.
     *
     * @return array<string, mixed> The options without the dropped ones.
     */
    private function applyDropOptions(array $options, ?string $model): array {
        $dropped = [];

        foreach ($this->configObject->getDropOptionsFor((string) $model) as $option) {
            if (array_key_exists($option, $options)) {
                unset($options[$option]);
                $dropped[] = $option;
            }
        }

        if (count($dropped) > 0) {
            $this->logDebug('Option dropped by config', [
                'provider' => $this->getName(),
                'model' => $model,
                'options' => $dropped,
            ]);
        }

        return $options;
    }

    /**
     * Evaluates the domain boundary and, when the latest user message is out of
     * scope, returns a synthetic ChatResponse without any HTTP call.
     *
     * Emits a status event and a boundary metric (blocked or allowed) so that
     * guardrail activity is traceable through the standard observability stack.
     * In shadow (log-only) mode the decision is reported but the request is
     * allowed to proceed (returns null).
     *
     * @param DomainBoundaries $boundaries The configured boundary.
     * @param Message[] $messages The conversation messages.
     * @param string|null $model The resolved model name.
     * @param string $requestId The request identifier.
     * @param RunContext $run The run the request belongs to.
     *
     * @return ChatResponse|null A synthetic redirect response, or null to proceed.
     */
    private function applyDomainBoundaries(
        DomainBoundaries $boundaries,
        array $messages,
        ?string $model,
        string $requestId,
        RunContext $run
    ): ?ChatResponse {
        $question = $this->latestUserMessage($messages);

        if ($question === null) {
            return null;
        }

        $decision = $boundaries->evaluate($question);
        $enforced = $decision->isBlocked() && !$decision->isShadow();

        $traceData = array_merge(
            $this->buildBaseMetricData($requestId, $this->getName(), $model),
            $decision->toArray()
        );
        $this->emitMetric($decision->isBlocked() ? 'boundary.blocked' : 'boundary.allowed', $traceData);
        $this->emitStatus(
            $run,
            $enforced ? Status::BOUNDARY_REDIRECT : Status::BOUNDARY_ALLOWED,
            $decision->toArray()
        );

        if (!$enforced) {
            return null;
        }

        $message = new Message(Role::ASSISTANT, (string) $decision->getRedirect());

        return new ChatResponse(
            $message,
            $model ?? '',
            new Usage(0, 0),
            'domain_boundary',
            $requestId
        );
    }

    /**
     * Calculates the actual cost of a request from real token usage.
     *
     * @param string $model The model that generated the response.
     * @param Usage|null $usage The token usage data.
     *
     * @return CostResult|null The cost, or null if pricing is not configured.
     */
    private function calculateCost(string $model, ?Usage $usage): ?CostResult {
        if ($this->pricing === null || $usage === null) {
            return null;
        }

        if (!$this->pricing->hasModel($model)) {
            return null;
        }

        $inputPrice = $this->pricing->getInputPrice($model);
        $outputPrice = $this->pricing->getOutputPrice($model);

        $cachedTokens = $usage->getCachedTokens();
        $cacheWriteTokens = $usage->getCacheWriteTokens();
        $uncachedTokens = $usage->getPromptTokens() - $cachedTokens - $cacheWriteTokens;

        $cachedPrice = $this->pricing->getCachedInputPrice($model) ?? $inputPrice;
        $cacheWritePrice = $this->pricing->getCacheWritePrice($model) ?? $inputPrice;

        $cachedInputCost = ($cachedTokens / 1_000_000) * $cachedPrice;
        $cacheWriteCost = ($cacheWriteTokens / 1_000_000) * $cacheWritePrice;
        $inputCost = ($uncachedTokens / 1_000_000) * $inputPrice + $cachedInputCost + $cacheWriteCost;
        $outputCost = ($usage->getCompletionTokens() / 1_000_000) * $outputPrice;

        return new CostResult(
            $inputCost,
            $outputCost,
            $model,
            $this->pricing->getCurrency(),
            $cachedInputCost,
            $cacheWriteCost
        );
    }

    /**
     * Executes multiple tool calls.
     *
     * Currently executes tools sequentially. The `parallel` option is reserved
     * for future implementation with async I/O support.
     *
     * For AgentTool instances with FULL_HISTORY strategy, the current
     * conversation context is injected before execution.
     *
     * @param ToolInterface[] $tools The available tools.
     * @param ToolCall[] $toolCalls The tool calls to execute.
     * @param bool $parallel Reserved for future parallel execution support.
     * @param Message[] $messages The current conversation messages for context injection.
     * @param RunContext $run The run the tool calls belong to. Tools that implement
     *        {@see RunAwareToolInterface} receive it with the id of their tool call.
     *
     * @param array<string, string> $answers The user's answers of a resumed run, by
     *        tool call id. A call with an answer is handled with it instead of run
     *        again (ADR-0066).
     *
     * @return array<string, array{name: string, output: string, duration_ms: int, ok: bool}> Results keyed by tool call ID.
     */
    private function executeTools(array $tools, array $toolCalls, bool $parallel, array $messages, RunContext $run, array $answers = []): array {
        $results = [];
        $cancellationToken = $run->getCancellationToken();
        $overallStart = microtime(true);

        foreach ($toolCalls as $toolCall) {
            // Check before each tool so a cancel during a long multi-tool turn
            // stops before the next tool runs. Placed before the per-tool
            // try/catch below so the cancellation propagates instead of being
            // captured as a tool failure.
            $cancellationToken?->throwIfCancelled();

            $tool = $this->findTool($tools, $toolCall->getName());
            $toolCallId = $toolCall->getId();

            // A spent time budget starts no new work (ADR-0067). A call that got
            // the user's answer still runs: it is the user's decision.
            $timeSpent = $run->getStats()->isTimeSpent() && !array_key_exists($toolCallId, $answers);

            $this->emitStatus($run, Status::TOOL_CALLING, [
                'tool' => $toolCall->getName(),
                'tool_call_id' => $toolCallId,
                'arguments' => $toolCall->getArguments(),
            ]);

            if (!$timeSpent) {
                $this->emitStatus($run, Status::TOOL_EXECUTING, [
                    'tool' => $toolCall->getName(),
                    'tool_call_id' => $toolCallId,
                ]);
            }

            // Inject conversation context for AgentTool with FULL_HISTORY strategy
            if ($tool instanceof AgentTool && $tool->getMessageStrategy() === AgentMessageStrategy::FULL_HISTORY) {
                $tool->setConversationContext($messages);
            }

            $ok = true;
            $error = null;
            $errorType = null;
            $exceptionClass = null;
            $output = '';
            $parts = [];

            $start = microtime(true);

            if ($timeSpent) {
                $this->reportTimeLimit($run);
                $ok = false;
                $errorType = Status::TOOL_ERROR_TIME_LIMIT;
                $error = 'The time limit of '.$run->getStats()->getTimeLimit().' seconds was reached, so this tool was not run.';

                // An agent is reported like the other limits that stop an agent.
                if ($tool instanceof AgentTool) {
                    $limit = new RunLimit(RunLimit::TIME, (float) $run->getStats()->getTimeLimit());
                    $this->emitStatus($run, Status::AGENT_LIMIT_REACHED, [
                        'agent' => $tool->getName(),
                        'tool_call_id' => $toolCallId,
                        'limit' => $limit->getLimit(),
                        'max' => $limit->getMax(),
                    ]);
                    $error = $limit->message($tool->getName());
                }
                $output = $error;
            } elseif ($tool === null) {
                // Tool not registered — surface as a per-tool failure rather
                // than a silent empty result.
                $ok = false;
                $errorType = Status::TOOL_ERROR_NOT_FOUND;
                $error = 'Tool not found: '.$toolCall->getName();
                $output = json_encode(['error' => $error]);
            } else {
                try {
                    // Tools that implement RunAwareToolInterface receive the run,
                    // which carries the cancellation token and the nesting to
                    // any nested agent run. The run is an argument, not state on
                    // the tool, so one tool instance can run inside itself.
                    if (array_key_exists($toolCallId, $answers)) {
                        // A tool that cannot take the answer gets it as its result.
                        $output = $tool instanceof InputAwareToolInterface
                            ? $tool->executeWithAnswer($toolCall->getArguments(), $answers[$toolCallId], $run->withToolCall($toolCallId))
                            : PendingInput::defaultResult($answers[$toolCallId]);
                    } else {
                        $output = $tool instanceof RunAwareToolInterface
                            ? $tool->executeInRun($toolCall->getArguments(), $run->withToolCall($toolCallId))
                            : $tool->execute($toolCall->getArguments());
                    }

                    // Only the top-level run can pause (ADR-0066). A question inside
                    // a nested run fails the call, so the agent's model can ask in
                    // its answer instead.
                    if ($output instanceof ToolResponse && $output->isInputRequest() && $run->getDepth() > 0) {
                        $ok = false;
                        $errorType = Status::TOOL_ERROR_INPUT_NOT_SUPPORTED;
                        $error = "Tool '{$toolCall->getName()}' asked the user a question, but pausing inside an agent "
                            .'is not supported yet. Ask the user in your answer instead.';
                        $output = json_encode(['error' => $error]);

                        $this->logDebug('Tool asked the user inside a nested run', [
                            'tool' => $toolCall->getName(),
                            'tool_call_id' => $toolCallId,
                            'depth' => $run->getDepth(),
                        ]);
                    }

                    // Deterministic failure signal via ToolResponse::error().
                    if ($output instanceof ToolResponse && $output->isError()) {
                        $ok = false;
                        $errorType = Status::TOOL_ERROR_RETURNED;
                        $error = $output->getText();
                    }

                    // Capture ToolResponse parts for multimodal results.
                    if ($output instanceof ToolResponse && $output->isMultimodal()) {
                        $parts = $output->getParts();
                    }
                } catch (\Throwable $e) {
                    // A cancelled run must stop, not be recorded as a tool
                    // failure. Conditional on the outer token being cancelled:
                    // a tool may deliberately throw OperationCancelledException
                    // from its own deadline token and let the model continue.
                    $cancellationToken?->throwIfCancelled();

                    // Guard execute() so one failing tool does not abort the
                    // remaining tool calls in the batch.
                    $ok = false;
                    $errorType = Status::TOOL_ERROR_EXCEPTION;
                    $error = $e->getMessage();
                    $exceptionClass = get_class($e);
                    $output = json_encode(['error' => $error]);

                    $this->logDebug('Tool execution threw', [
                        'tool' => $toolCall->getName(),
                        'tool_call_id' => $toolCallId,
                        'exception_class' => $exceptionClass,
                        'error' => $error,
                    ]);
                }
            }

            $duration = (int) ((microtime(true) - $start) * 1000);
            $run->getTrace()->recordToolCall($toolCall->getName(), $ok);

            if ($ok) {
                $this->emitStatus($run, Status::TOOL_COMPLETED, [
                    'tool' => $toolCall->getName(),
                    'tool_call_id' => $toolCallId,
                    'duration_ms' => $duration,
                    'ok' => true,
                    'multimodal' => !empty($parts),
                    'parts_count' => count($parts),
                ] + ($output instanceof ToolResponse && $output->isInputRequest() ? ['needs_input' => true] : []));
            } else {
                // Emit TOOL_FAILED for status-switching consumers; TOOL_COMPLETED
                // is intentionally not emitted on failure. The `ok`/`error`/
                // `error_type` fields are also provided for single-event consumers.
                $context = [
                    'tool' => $toolCall->getName(),
                    'tool_call_id' => $toolCallId,
                    'duration_ms' => $duration,
                    'ok' => false,
                    'error' => $error,
                    'error_type' => $errorType,
                ];

                if ($exceptionClass !== null) {
                    $context['exception_class'] = $exceptionClass;
                }

                $this->emitStatus($run, Status::TOOL_FAILED, $context);
            }

            $results[$toolCall->getId()] = [
                'name' => $toolCall->getName(),
                'output' => (string) $output,
                'parts' => $parts,
                'duration_ms' => $duration,
                'ok' => $ok,
                // An error result is never final, so a failed tool cannot end the loop.
                'final' => $output instanceof ToolResponse && $output->isFinal(),
                // A question for the user pauses the loop (ADR-0066).
                'input' => $output instanceof ToolResponse && $output->isInputRequest()
                    ? new PendingInput($toolCallId, $toolCall->getName(), $toolCall->getArguments(), (string) $output->getQuestion(), $output->getInputOptions())
                    : null,
            ];
        }

        // Log total tool execution time if multiple tools
        if (count($toolCalls) > 1) {
            $totalDuration = (int) ((microtime(true) - $overallStart) * 1000);
            $this->logDebug('Multiple tools executed', [
                'tool_count' => count($toolCalls),
                'total_duration_ms' => $totalDuration,
            ]);
        }

        return $results;
    }

    /**
     * Finds a tool by name from an array of tools.
     *
     * @param ToolInterface[] $tools The available tools.
     * @param string $name The tool name to find.
     *
     * @return ToolInterface|null The matching tool, or null if not found.
     */
    private function findTool(array $tools, string $name): ?ToolInterface {
        foreach ($tools as $tool) {
            if ($tool->getName() === $name) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * Returns whether the given messages fit within the configured context
     * strategy's budget — i.e. the strategy would not truncate them.
     *
     * Reuses each strategy's own budget definition (via its truncate()) without
     * requiring extra interface methods. A NoTruncationStrategy that throws is
     * treated as "does not fit" so the caller can shed groups first.
     *
     * @param Message[] $messages The messages to test.
     * @param ToolInterface[] $tools Tools that also consume tokens.
     *
     * @return bool True if the strategy leaves the messages unchanged.
     */
    private function fitsContextStrategy(array $messages, array $tools): bool {
        if ($this->contextStrategy === null) {
            return true;
        }

        try {
            $after = $this->contextStrategy->truncate($messages, 0, $tools);
        } catch (ContextOverflowException $e) {
            return false;
        }

        return count($after) === count($messages);
    }

    /**
     * Returns the content of the most recent user message, or null if none.
     *
     * @param Message[] $messages The conversation messages.
     *
     * @return string|null The latest user message content, or null.
     */
    private function latestUserMessage(array $messages): ?string {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]->getRole() === Role::USER->value) {
                return $messages[$i]->getContent();
            }
        }

        return null;
    }

    /**
     * Recalls relevant memories and injects them into the system message.
     *
     * @param Message[] $messages The conversation messages.
     * @return Message[] The messages with memories injected.
     */
    private function recallAndInjectMemories(array $messages): array {
        // Find last user message content
        $lastUserContent = null;

        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]->getRole() === Role::USER->value) {
                $lastUserContent = $messages[$i]->getContent();
                break;
            }
        }

        if ($lastUserContent === null) {
            return $messages;
        }

        $memories = $this->memory->recall($lastUserContent);

        if (empty($memories)) {
            return $messages;
        }

        $memoryText = "\n\n## Relevant Knowledge (from memory)\n";

        foreach ($memories as $m) {
            $memoryText .= '- '.$m->getText()."\n";
        }

        // Find system message and append memories
        foreach ($messages as $i => $msg) {
            if ($msg->getRole() === Role::SYSTEM->value) {
                $messages[$i] = new Message(Role::SYSTEM, $msg->getContent().$memoryText);

                return $messages;
            }
        }

        // No system message — prepend one with memories
        array_unshift($messages, new Message(Role::SYSTEM, trim($memoryText)));

        return $messages;
    }

    /**
     * Produces a compact textual summary of dropped tool-call groups using the
     * provided summarizer. Failures degrade gracefully to an empty string so a
     * summarization error never breaks the main turn.
     *
     * @param array<int, Message[]> $droppedUnits The dropped groups.
     * @param ProviderInterface $summarizer The summarizer provider.
     *
     * @return string The summary text, or empty string on failure.
     */
    private function summarizeDroppedGroups(array $droppedUnits, ProviderInterface $summarizer): string {
        $lines = [];

        foreach ($droppedUnits as $unit) {
            foreach ($unit as $message) {
                $result = $message->getToolResult();

                if ($result !== null) {
                    $lines[] = $result->getName().': '.$result->getContent();
                } elseif ($message->hasToolCalls()) {
                    foreach ($message->getToolCalls() as $call) {
                        $lines[] = 'called '.$call->getName();
                    }
                }
            }
        }

        if ($lines === []) {
            return '';
        }

        try {
            $response = $summarizer->chat([
                new Message(
                    Role::USER,
                    "Summarize the following tool call results concisely, preserving key "
                    ."facts needed to continue the task:\n\n".implode("\n", $lines)
                ),
            ]);

            return trim($response->getMessage()->getContent());
        } catch (\Throwable $e) {
            $this->logWarning('Mid-loop summarization failed; dropped groups omitted', [
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }

    /**
     * Applies pairing-safe context truncation between tool-execution iterations.
     *
     * Groups the conversation into atomic tool-call units
     * (see {@see ToolCallGrouping}) and, if the configured context strategy
     * would truncate the current conversation, removes whole oldest groups
     * until the set fits — never leaving an orphaned tool_calls message or an
     * orphaned tool result. The system message and the most recent tool-call
     * group are preserved.
     *
     * For {@see ToolLoopOverflowBehavior::SUMMARIZE}, the content of dropped
     * groups is condensed into a single injected assistant message (via the
     * resolved summarizer) so the gist of earlier tool activity is retained
     * while pairing stays intact.
     *
     * @param Message[] $messages The accumulated conversation.
     * @param ToolInterface[] $tools Tools in play (count toward the budget).
     * @param ToolLoopOverflowBehavior $behavior Drop vs. summarize.
     * @param ProviderInterface|null $summarizer Resolved summarizer for SUMMARIZE.
     *
     * @return Message[] The possibly truncated conversation.
     */
    private function truncateBetweenToolIterations(
        array $messages,
        array $tools,
        ToolLoopOverflowBehavior $behavior,
        ?ProviderInterface $summarizer
    ): array {
        if ($this->contextStrategy === null || $this->fitsContextStrategy($messages, $tools)) {
            return $messages;
        }

        $units = ToolCallGrouping::group($messages);

        // Identify droppable groups: multi-message tool-call groups that are not
        // the most recent one, and are not the system message. Drop oldest-first.
        $lastGroupIndex = -1;

        foreach ($units as $i => $unit) {
            if (count($unit) > 1 || $unit[0]->hasToolCalls()) {
                $lastGroupIndex = $i;
            }
        }

        $droppedUnits = [];
        $kept = $units;

        foreach ($units as $i => $unit) {
            if ($this->fitsContextStrategy(ToolCallGrouping::flatten($kept), $tools)) {
                break;
            }

            if ($i === $lastGroupIndex) {
                continue; // never drop the active (most recent) tool-call group
            }

            if ($unit[0]->getRole() === Role::SYSTEM->value) {
                continue; // preserve system message
            }

            // Only drop tool-call groups here; plain messages are left to the
            // strategy's own handling on the final rebuild.
            if (count($unit) > 1 || $unit[0]->hasToolCalls()) {
                $droppedUnits[] = $unit;
                unset($kept[$i]);
            }
        }

        $result = ToolCallGrouping::flatten($kept);

        if ($behavior === ToolLoopOverflowBehavior::SUMMARIZE
            && $summarizer !== null && $droppedUnits !== []) {
            $summary = $this->summarizeDroppedGroups($droppedUnits, $summarizer);

            if ($summary !== '') {
                // Inject the summary immediately after the system message (if any)
                // so recency ordering of the remaining turns is preserved.
                $summaryMessage = new Message(
                    Role::ASSISTANT,
                    'Summary of earlier tool activity: '.$summary
                );
                $insertAt = (isset($result[0]) && $result[0]->getRole() === Role::SYSTEM->value) ? 1 : 0;
                array_splice($result, $insertAt, 0, [$summaryMessage]);
            }
        }

        $removed = count($messages) - count($result);

        if ($removed > 0) {
            $this->logWarning('Mid-loop context truncation applied', [
                'behavior' => $behavior->name,
                'removed_messages' => $removed,
                'dropped_groups' => count($droppedUnits),
            ]);
        }

        return $result;
    }
    use AuditTrait;

    /**
     * Builds the HTTP request for a chat completion call.
     *
     * @param Message[] $messages The conversation messages.
     * @param array<string, mixed> $options Additional options.
     *
     * @return HttpRequest The HTTP request to send.
     */
    abstract protected function buildChatRequest(array $messages, array $options): HttpRequest;

    /**
     * Builds the HTTP request for an embeddings call.
     *
     * @param string|string[] $input The text input(s) to embed.
     * @param array<string, mixed> $options Additional options.
     *
     * @return HttpRequest The HTTP request to send.
     */
    abstract protected function buildEmbedRequest(string|array $input, array $options): HttpRequest;

    /**
     * Builds the HTTP request for an image generation call.
     *
     * @param ImageRequest $request The image generation request.
     *
     * @return HttpRequest The HTTP request to send.
     */
    abstract protected function buildImageRequest(ImageRequest $request): HttpRequest;

    /**
     * Builds an incremental chat request by appending new messages to an existing request.
     *
     * Default implementation rebuilds from scratch using all messages.
     * Providers can override for optimized incremental building that avoids
     * re-formatting existing messages using only newMessages.
     *
     * The tool loop calls this only when messages were appended to the
     * conversation since the previous request, so the previous request
     * corresponds to the first `count($allMessages) - count($newMessages)`
     * messages and `$newMessages` can be appended to it. When messages were
     * removed or replaced (context truncation), the loop calls
     * {@see AbstractClient::buildChatRequest()} instead, so overrides never
     * have to detect that case.
     *
     * @param HttpRequest $previousRequest The previous HTTP request.
     * @param Message[] $allMessages All messages in the conversation.
     * @param Message[] $newMessages Only the new messages added since last request.
     * @param array<string, mixed> $options Additional options.
     *
     * @return HttpRequest The updated HTTP request.
     */
    protected function buildIncrementalChatRequest(
        HttpRequest $previousRequest,
        array $allMessages,
        array $newMessages,
        array $options
    ): HttpRequest {
        // Default: full rebuild using all messages
        return $this->buildChatRequest($allMessages, $options)
            ->withCancellationToken($this->cancellationFrom($options));
    }

    /**
     * Builds the HTTP request for a streaming chat completion call.
     *
     * @param Message[] $messages The conversation messages.
     * @param array<string, mixed> $options Additional options.
     *
     * @return HttpRequest The HTTP request to send.
     */
    abstract protected function buildStreamChatRequest(array $messages, array $options): HttpRequest;

    /**
     * Executes the streaming chat request.
     *
     * @param HttpRequest $request The HTTP request to send.
     * @param callable $onToken Token callback.
     * @param callable|null $onComplete Completion callback.
     * @param callable|null $onError Error callback.
     */
    abstract protected function doStreamChat(
        HttpRequest $request,
        callable $onToken,
        ?callable $onComplete,
        ?callable $onError
    ): void;

    /**
     * Formats new messages for incremental request building.
     *
     * Override in providers to format messages in their specific format.
     *
     * @param Message[] $messages The new messages to format.
     *
     * @return array<int, array<string, mixed>> Formatted messages.
     */
    protected function formatMessagesForIncremental(array $messages): array {
        return [];
    }

    /**
     * Inspects an HTTP response and throws the appropriate exception for errors.
     *
     * @param HttpResponse $response The HTTP response to check.
     *
     * @throws AuthenticationException If status is 401 or 403.
     * @throws RateLimitException If status is 429.
     * @throws ProviderException If status indicates a server error.
     */
    abstract protected function handleErrorResponse(HttpResponse $response): void;
    use LoggerTrait;
    use MetricsTrait;

    /**
     * Parses an HTTP response into a ChatResponse.
     *
     * @param HttpResponse $response The HTTP response from the provider.
     *
     * @return ChatResponse The parsed chat response.
     */
    abstract protected function parseChatResponse(HttpResponse $response): ChatResponse;

    /**
     * Parses an HTTP response into an EmbeddingResponse.
     *
     * @param HttpResponse $response The HTTP response from the provider.
     *
     * @return EmbeddingResponse The parsed embedding response.
     */
    abstract protected function parseEmbedResponse(HttpResponse $response): EmbeddingResponse;

    /**
     * Parses an HTTP response into an ImageResponse.
     *
     * @param HttpResponse $response The HTTP response from the provider.
     *
     * @return ImageResponse The parsed image response.
     */
    abstract protected function parseImageResponse(HttpResponse $response): ImageResponse;

    /**
     * Whether this provider can surface tool calls from a streamed response.
     *
     * Providers whose streaming handler parses tool calls (Anthropic, Google,
     * OpenAI, Bedrock Converse) return true; those that cannot (e.g. the Bedrock
     * Invoke strategy) override this to false so the streaming auto-execute tool
     * loop fails loudly instead of silently never progressing (ADR-0060).
     *
     * @return bool True if streamed tool calls are supported.
     */
    protected function supportsStreamingToolCalls(): bool {
        return true;
    }

    /**
     * Builds the options array for the final synthesis request (ADR-0059).
     *
     * Removes tools and disables auto-execution so the model must answer in
     * text. All other options (model, cancellation token, etc.) are preserved.
     *
     * @param array<string, mixed> $options The original chat options.
     *
     * @return array<string, mixed> Options with tools removed.
     */
    private function synthesisOptions(array $options): array {
        unset(
            $options[ChatOption::TOOLS],
            $options[ChatOption::AUTO_EXECUTE_TOOLS],
            $options[ChatOption::FINAL_SYNTHESIS_ON_MAX_ITERATIONS]
        );

        return $options;
    }

    /**
     * Appends the optional synthesis prompt (ADR-0059) to the message list.
     *
     * When ChatOption::FINAL_SYNTHESIS_PROMPT is a non-empty string it is added
     * as a trailing user message instructing the model to answer; otherwise the
     * messages are returned unchanged.
     *
     * @param Message[] $messages The conversation up to the last completed tool round.
     * @param array<string, mixed> $options The original chat options.
     *
     * @return Message[] The messages, possibly with a synthesis prompt appended.
     */
    private function synthesisMessages(array $messages, array $options): array {
        $prompt = $options[ChatOption::FINAL_SYNTHESIS_PROMPT] ?? null;

        if (is_string($prompt) && $prompt !== '') {
            $messages[] = new Message(Role::USER, $prompt);
        }

        return $messages;
    }

    /**
     * Returns the response that ends a tool loop, when every tool result of an
     * iteration is final.
     *
     * @param array<string, array{name: string, output: string, final: bool}> $toolResults
     *        The results of one iteration, from {@see executeTools()}. The loop only
     *        executes tools when the model asked for at least one, so it is never empty.
     * @param string $model The model of the response that asked for the tools.
     *
     * @return ChatResponse|null The response, with the final texts joined by a blank
     *         line, or null when at least one result is not final.
     */
    private function finalToolResponse(array $toolResults, string $model): ?ChatResponse {
        foreach ($toolResults as $result) {
            if (!$result['final']) {
                return null;
            }
        }

        return new ChatResponse(
            new Message(Role::ASSISTANT, implode("\n\n", array_column($toolResults, 'output'))),
            $model,
            null,
            ChatResponse::FINISH_TOOL_FINAL
        );
    }

    /**
     * Reads a run limit option.
     *
     * @param array<string, mixed> $options The chat options.
     * @param string $name The option name.
     *
     * @return int|null The limit, or null when the option is not set.
     *
     * @throws InvalidConfigException If the value is not a non-negative integer.
     */
    private function limitOption(array $options, string $name): ?int {
        $value = $options[$name] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_int($value) || $value < 0) {
            throw new InvalidConfigException("ChatOption '$name' must be a non-negative integer or null.", $name);
        }

        return $value;
    }

    /**
     * Maps the error response of a streaming request to the provider's exception.
     *
     * @param HttpErrorResponseException $e The error raised by the HTTP client.
     * @param string|null $model The model of the call.
     *
     * @return AiException The exception {@see handleErrorResponse()} raises for the
     *         response, or a {@see ProviderException} if it raises none.
     */
    private function mapStreamingErrorResponse(HttpErrorResponseException $e, ?string $model): AiException {
        try {
            $this->raiseForChatResponse($e->getResponse(), $model);
        } catch (AiException $mapped) {
            return $mapped;
        }

        return new ProviderException(
            $this->getName().' returned HTTP '.$e->getResponse()->getStatusCode().' to a streaming request.',
            $e->getResponse()->getStatusCode(),
            null,
            $e
        );
    }

    /**
     * Returns the nested run results a response of the given run should carry.
     *
     * Only the top-level run reports them. A nested run leaves its results with
     * the run that started it.
     *
     * @param RunContext $run The run that produced the response.
     *
     * @return RunResult[] The results, or an empty array for a nested run.
     */
    private function nestedRunsOf(RunContext $run): array {
        return $run->getDepth() === 0 ? $run->getStats()->getResults() : [];
    }

    /**
     * Removes a refused sampling hint from the options and logs a warning.
     *
     * @param array<string, mixed> $options The options of the call.
     * @param string $hint The hint to remove.
     * @param UnsupportedParameterException $refusal The refusal that names it.
     * @param string|null $model The model of the call.
     */
    private function dropRefusedHint(array &$options, string $hint, UnsupportedParameterException $refusal, ?string $model): void {
        $this->logWarning('Retrying without a refused sampling hint', [
            'provider' => $this->getName(),
            'model' => $model,
            'option' => $hint,
            'reason' => $refusal->getReason(),
            'value' => $options[$hint],
        ]);
        unset($options[$hint]);
    }

    /**
     * Returns the sampling hint a refusal allows the call to retry without.
     *
     * Only when the call set ChatOption::RETRY_WITHOUT_REFUSED_HINTS and has not
     * retried yet, the refused option is a sampling hint, and the call sent it.
     * For a conflict the last-named option is chosen, so one hint survives.
     *
     * @param UnsupportedParameterException $refusal The refusal.
     * @param array<string, mixed> $options The options of the call.
     * @param bool $retried Whether the call already retried.
     *
     * @return string|null The hint to drop, or null when the refusal must be thrown.
     */
    private function droppableHint(UnsupportedParameterException $refusal, array $options, bool $retried): ?string {
        if ($retried || ($options[ChatOption::RETRY_WITHOUT_REFUSED_HINTS] ?? false) !== true) {
            return null;
        }

        $parameters = $refusal->getParameters();
        $hint = $refusal->getReason() === UnsupportedParameterException::REASON_CONFLICT
            ? $parameters[count($parameters) - 1]
            : $parameters[0];

        if (!in_array($hint, self::SAMPLING_HINTS, true) || !array_key_exists($hint, $options)) {
            return null;
        }

        return $hint;
    }

    /**
     * Emits a status event of a run.
     *
     * The event is tagged with the run (see {@see RunContext::tag()}). It goes to
     * the emitter of the top-level run, so a nested run's events reach the
     * consumer of the whole request. A nested run on a client whose emitter is a
     * different one also emits the untagged event to that emitter, as it did before
     * runs existed.
     *
     * @param RunContext $run The run the event belongs to.
     * @param string $status A {@see Status} constant.
     * @param array<string, mixed> $context The event data.
     */
    private function emitStatus(RunContext $run, string $status, array $context = []): void {
        $sink = $run->getEventSink() ?? $this->statusEmitter;

        if ($run->getDepth() > 0 && $sink !== $this->statusEmitter) {
            $this->statusEmitter->emit($status, $context);
        }

        $sink->emit($status, $run->tag($context));
    }

    /**
     * Returns the state to pause with, when a tool of the iteration asked the user.
     *
     * The other tool calls of the iteration have run. Their results are kept, and
     * the state holds the conversation up to the assistant turn that asked, the
     * usage so far, and the counters and nested results of the run. A paused
     * status lists the questions.
     *
     * @param array<string, array{name: string, output: string, parts: array, input: PendingInput|null}> $toolResults
     *        The results of the iteration, from {@see executeTools()}.
     * @param Message[] $messages The conversation, ending with the assistant turn that asked.
     * @param int $iteration The current iteration.
     * @param string|null $model The model of the call.
     * @param RunContext $run The run.
     * @param array<int, Usage|null> $requestUsages The usage of each request so far.
     *
     * @return PausedRun|null The state, or null when no tool asked.
     */
    private function pauseRun(array $toolResults, array $messages, int $iteration, ?string $model, RunContext $run, array $requestUsages): ?PausedRun {
        $pending = [];
        $completed = [];

        foreach ($toolResults as $toolCallId => $result) {
            if ($result['input'] !== null) {
                $pending[] = $result['input'];
            } else {
                $completed[(string) $toolCallId] = new ToolResult((string) $toolCallId, $result['output'], $result['name'], $result['parts']);
            }
        }

        if (count($pending) === 0) {
            return null;
        }

        $this->emitStatus($run, Status::PAUSED, [
            'pending_inputs' => array_map(fn (PendingInput $p): array => [
                'tool_call_id' => $p->getToolCallId(),
                'tool' => $p->getTool(),
                'question' => $p->getQuestion(),
                'options' => $p->getOptions(),
            ], $pending),
        ]);

        return new PausedRun(
            $run->getRunId(),
            time(),
            $this->getName(),
            (string) $model,
            $messages,
            $completed,
            $pending,
            $iteration,
            Usage::sum($requestUsages),
            $run->getStats()->getResults(),
            $run->getStats()->toArray(),
            $run->getStats()->getTimeUsed()
        );
    }

    /**
     * Raises the provider's exception for an error response of a chat request.
     *
     * Same as {@see handleErrorResponse()}, but an {@see UnsupportedParameterException}
     * also names the model of the call, which the provider's error does not.
     *
     * @param HttpResponse $response The response.
     * @param string|null $model The model the request was sent to.
     *
     * @throws AiException The provider's exception, when the response is an error.
     */
    private function raiseForChatResponse(HttpResponse $response, ?string $model): void {
        try {
            $this->handleErrorResponse($response);
        } catch (UnsupportedParameterException $e) {
            throw $model !== null && $model !== '' && $e->getModel() === null ? $e->withModel($model) : $e;
        }
    }

    /**
     * Records what a parsed response cost on the trace of the run.
     *
     * @param RunContext $run The run the response belongs to.
     * @param ChatResponse $response The parsed response of one request.
     */
    private function recordResponse(RunContext $run, ChatResponse $response): void {
        $run->getTrace()->recordUsage($response->getUsage());
        $run->getTrace()->recordCost($this->calculateCost($response->getModel(), $response->getUsage()));
    }

    /**
     * Returns the context of the run that is starting.
     *
     * A context passed in {@see ChatOption::RUN_CONTEXT} belongs to a nested run
     * started by a tool and is used as is, after its depth is checked against the
     * limit of its tree. Otherwise this is a top-level run and a new root context
     * is created with the run's cancellation token and the limits from
     * {@see ChatOption::MAX_AGENT_DEPTH} and {@see ChatOption::MAX_AGENT_CALLS}.
     *
     * @param array<string, mixed> $options The chat options.
     *
     * @return RunContext The context of this run.
     *
     * @throws \WebFiori\Ai\Exception\RunLimitException If the given context is deeper than its tree allows.
     * @throws InvalidConfigException If a limit option is not a non-negative integer.
     */
    private function resolveRunContext(array $options): RunContext {
        $context = $options[ChatOption::RUN_CONTEXT] ?? null;

        if ($context instanceof RunContext) {
            // The limits of the tree were fixed by its top-level run. A nested run
            // started with a context that is already too deep does not start.
            $limit = $context->getDepth() > 0
                ? $context->getStats()->findExceededLimit($context->getDepth())
                : null;

            if ($limit !== null) {
                throw $limit->toException($context->getAgent());
            }

            return $context;
        }

        return RunContext::root(
            $this->cancellationFrom($options),
            new RunStats(
                $this->limitOption($options, ChatOption::MAX_AGENT_DEPTH),
                $this->limitOption($options, ChatOption::MAX_AGENT_CALLS),
                $this->timeLimitOption($options),
                0.0,
                null,
                $options[ChatOption::RUN_TIME_SCOPE] ?? RunTimeScope::CALL
            ),
            $this->statusEmitter
        );
    }

    /**
     * Returns the time budget of a call, after checking ChatOption::RUN_TIME_LIMIT
     * and ChatOption::RUN_TIME_SCOPE.
     *
     * @param array<string, mixed> $options The chat options.
     *
     * @return float|null The budget in seconds, or null for none.
     *
     * @throws InvalidConfigException If the limit is not a positive, finite number,
     *         the scope is not a RunTimeScope, or the scope is set without a limit.
     */
    private function timeLimitOption(array $options): ?float {
        $limit = $options[ChatOption::RUN_TIME_LIMIT] ?? null;
        $scope = $options[ChatOption::RUN_TIME_SCOPE] ?? null;

        if ($scope !== null && !$scope instanceof RunTimeScope) {
            throw new InvalidConfigException('ChatOption::RUN_TIME_SCOPE must be a RunTimeScope.', ChatOption::RUN_TIME_SCOPE);
        }

        if ($limit === null) {
            if ($scope !== null) {
                throw new InvalidConfigException('ChatOption::RUN_TIME_SCOPE needs ChatOption::RUN_TIME_LIMIT, the budget it applies to.', ChatOption::RUN_TIME_SCOPE);
            }

            return null;
        }

        if ((!is_int($limit) && !is_float($limit)) || !is_finite($limit) || $limit <= 0) {
            throw new InvalidConfigException('ChatOption::RUN_TIME_LIMIT must be a positive number of seconds.', ChatOption::RUN_TIME_LIMIT);
        }

        return (float) $limit;
    }

    /**
     * Returns the paused run a call resumes, after checking the resume options.
     *
     * @param Message[] $messages The messages of the call.
     * @param array<string, mixed> $options The chat options.
     *
     * @return PausedRun|null The state, or null for a normal call.
     *
     * @throws InvalidConfigException If ChatOption::RESUME is not a state, an array
     *         or null, an answer is given without a state, a state without an
     *         answer, or a state together with messages.
     * @throws ResumeStateException If an array state is not valid.
     */
    private function resolveResume(array $messages, array $options): ?PausedRun {
        $state = $options[ChatOption::RESUME] ?? null;

        if ($state === null) {
            if (array_key_exists(ChatOption::RESUME_ANSWER, $options)) {
                throw new InvalidConfigException(
                    'ChatOption::RESUME_ANSWER needs ChatOption::RESUME, the paused run it answers.',
                    ChatOption::RESUME_ANSWER
                );
            }

            return null;
        }

        $signingKey = $options[ChatOption::RESUME_SIGNING_KEY] ?? null;

        if ($signingKey !== null && !is_string($signingKey) && !is_array($signingKey)) {
            throw new InvalidConfigException(
                'ChatOption::RESUME_SIGNING_KEY must be a string of at least 32 bytes, or a list of them.',
                ChatOption::RESUME_SIGNING_KEY
            );
        }

        if (is_array($state)) {
            $signed = array_key_exists('signature', $state);
            $state = PausedRun::fromArray($state, $signingKey);

            if ($signed && $signingKey === null) {
                // Usually one server misses its key.
                $this->logWarning('signed resume state accepted without verification', [
                    'provider' => $this->getName(),
                    'paused_run_id' => $state->getRunId(),
                ]);
            }
        } elseif ($state instanceof PausedRun && $signingKey !== null) {
            $state->requireVerified($signingKey);
        }

        if (!$state instanceof PausedRun) {
            throw new InvalidConfigException(
                'ChatOption::RESUME must be a PausedRun, the array of its toArray(), or null; got '.get_debug_type($state).'.',
                ChatOption::RESUME
            );
        }

        $this->checkStateAge($state, $options[ChatOption::RESUME_MAX_AGE] ?? null);

        if (!array_key_exists(ChatOption::RESUME_ANSWER, $options)) {
            throw new InvalidConfigException(
                'Resuming a paused run needs the user\'s answer in ChatOption::RESUME_ANSWER.',
                ChatOption::RESUME_ANSWER
            );
        }

        if (count($messages) > 0) {
            throw new InvalidConfigException(
                'The paused run carries the conversation, so a call that resumes it must pass no messages.',
                ChatOption::RESUME
            );
        }

        return $state;
    }

    /**
     * Checks the age of a paused run against ChatOption::RESUME_MAX_AGE.
     *
     * @param PausedRun $state The paused run.
     * @param mixed $maxAge The option value, or null for no limit.
     *
     * @throws InvalidConfigException If the option is not a positive integer.
     * @throws ResumeStateException If the state is older than the limit, or from the future.
     */
    private function checkStateAge(PausedRun $state, mixed $maxAge): void {
        if ($maxAge === null) {
            return;
        }

        if (!is_int($maxAge) || $maxAge < 1) {
            throw new InvalidConfigException(
                'ChatOption::RESUME_MAX_AGE must be a positive number of seconds.',
                ChatOption::RESUME_MAX_AGE
            );
        }
        $age = time() - $state->getCreatedAt();

        if ($age > $maxAge || -$age > PausedRun::CLOCK_SKEW) {
            throw new ResumeStateException(
                ResumeStateException::REASON_EXPIRED,
                $age > $maxAge
                    ? "The paused run is $age seconds old, older than ChatOption::RESUME_MAX_AGE ($maxAge)."
                    : 'The paused run was created '.(-$age).' seconds in the future.'
            );
        }
    }

    /**
     * Checks that a paused run can be resumed with the options of the call.
     *
     * @param PausedRun $state The paused run.
     * @param array<string, mixed> $options The chat options.
     * @param ToolInterface[] $tools The tools of the call.
     *
     * @return array<string, string> The answers by tool call id, in the order of the questions.
     *
     * @throws InvalidConfigException If the tool loop is off, the call is part of
     *         another run, or the answer is not a string or a map of strings.
     * @throws ResumeStateException If an answer is missing or answers nothing, or
     *         a tool that asked is not in the tools of the call.
     */
    private function checkResumable(PausedRun $state, array $options, array $tools): array {
        if (!($options[ChatOption::AUTO_EXECUTE_TOOLS] ?? false) || count($tools) === 0) {
            throw new InvalidConfigException(
                'Resuming a paused run needs the tool loop: set ChatOption::AUTO_EXECUTE_TOOLS to true '
                .'and pass the tools of the paused run in ChatOption::TOOLS.',
                ChatOption::AUTO_EXECUTE_TOOLS
            );
        }

        if (($options[ChatOption::RUN_CONTEXT] ?? null) !== null) {
            throw new InvalidConfigException(
                'A paused run is resumed as a top-level run, so ChatOption::RUN_CONTEXT cannot be set.',
                ChatOption::RUN_CONTEXT
            );
        }

        $pendingIds = array_map(fn (PendingInput $p): string => $p->getToolCallId(), $state->getPendingInputs());
        $answers = $this->answersByToolCall($options[ChatOption::RESUME_ANSWER], $pendingIds);
        $ordered = [];

        foreach ($pendingIds as $id) {
            if (!array_key_exists($id, $answers)) {
                throw new ResumeStateException(
                    ResumeStateException::REASON_MISSING_ANSWER,
                    "No answer for tool call '$id' of the paused run."
                );
            }
            $ordered[$id] = $answers[$id];
            unset($answers[$id]);
        }

        foreach (array_keys($answers) as $id) {
            throw new ResumeStateException(
                ResumeStateException::REASON_UNKNOWN_ANSWER,
                "Tool call '$id' did not ask a question in the paused run."
            );
        }

        foreach ($state->getPendingInputs() as $pending) {
            if ($this->findTool($tools, $pending->getTool()) === null) {
                throw new ResumeStateException(
                    ResumeStateException::REASON_TOOL_NOT_AVAILABLE,
                    "Tool '{$pending->getTool()}' asked a question in the paused run, but it is not in ChatOption::TOOLS."
                );
            }
        }

        return $ordered;
    }

    /**
     * Turns the answer option of a resuming call into a map from tool call id to answer.
     *
     * @param mixed $answer The value of ChatOption::RESUME_ANSWER.
     * @param string[] $pendingIds The tool call ids of the questions.
     *
     * @return array<string, string> The answers.
     *
     * @throws InvalidConfigException If the answer is not a string or a map of strings.
     * @throws ResumeStateException If a single string answers several questions.
     */
    private function answersByToolCall(mixed $answer, array $pendingIds): array {
        if (is_string($answer)) {
            if (count($pendingIds) !== 1) {
                throw new ResumeStateException(
                    ResumeStateException::REASON_MISSING_ANSWER,
                    'One answer was given, but the paused run asks '.count($pendingIds).' questions ('
                    .implode(', ', $pendingIds).'). Pass a map from tool call id to answer.'
                );
            }

            return [$pendingIds[0] => $answer];
        }

        $invalid = new InvalidConfigException(
            'ChatOption::RESUME_ANSWER must be a string, or a map from tool call id to a string answer.',
            ChatOption::RESUME_ANSWER
        );

        if (!is_array($answer)) {
            throw $invalid;
        }
        $answers = [];

        foreach ($answer as $id => $text) {
            if (!is_string($text)) {
                throw $invalid;
            }
            $answers[(string) $id] = $text;
        }

        return $answers;
    }

    /**
     * Returns the context of a resumed run, and reports the resume.
     *
     * The run is a new top-level run whose counters and limits are those of the run
     * that paused, so a pause cannot reset ChatOption::MAX_AGENT_CALLS.
     *
     * @param PausedRun $state The paused run.
     * @param array<string, string> $answers The answers by tool call id.
     * @param string|null $model The model of the call.
     * @param array<string, mixed> $options The chat options.
     *
     * @return RunContext The context.
     */
    private function resumeRunContext(PausedRun $state, array $answers, ?string $model, array $options): RunContext {
        $run = RunContext::root(
            $this->cancellationFrom($options),
            RunStats::restore($state->getStats(), $state->getNestedRuns(), $this->timeLimitOption($options), $state->getTimeUsed(), null, $options[ChatOption::RUN_TIME_SCOPE] ?? RunTimeScope::CALL),
            $this->statusEmitter
        );

        if ($model !== $state->getModel()) {
            $this->logWarning('Resuming a paused run with another model', [
                'provider' => $this->getName(),
                'paused_model' => $state->getModel(),
                'model' => $model,
            ]);
        }

        $this->emitStatus($run, Status::RESUMED, [
            'paused_run_id' => $state->getRunId(),
            'answered' => array_keys($answers),
        ]);

        return $run;
    }

    /**
     * Returns the results of the iteration that paused, with the answers applied.
     *
     * The calls that asked are handled with their answers. The other calls keep the
     * results they had when the run paused. The results are in the order of the calls.
     *
     * @param PausedRun $state The paused run.
     * @param array<string, string> $answers The answers by tool call id.
     * @param ToolInterface[] $tools The tools of the call.
     * @param ToolCall[] $toolCalls The calls of the assistant turn that asked.
     * @param bool $parallel Passed to {@see executeTools()}.
     * @param Message[] $messages The conversation.
     * @param RunContext $run The run.
     *
     * @return array<string, array<string, mixed>> The results, as {@see executeTools()} returns them.
     */
    private function resumedToolResults(PausedRun $state, array $answers, array $tools, array $toolCalls, bool $parallel, array $messages, RunContext $run): array {
        $answered = $this->executeTools(
            $tools,
            array_values(array_filter($toolCalls, fn (ToolCall $call): bool => array_key_exists($call->getId(), $answers))),
            $parallel,
            $messages,
            $run,
            $answers
        );
        $completed = $state->getCompletedResults();
        $results = [];

        foreach ($toolCalls as $call) {
            $id = $call->getId();

            if (array_key_exists($id, $answered)) {
                $results[$id] = $answered[$id];
            } elseif (array_key_exists($id, $completed)) {
                $result = $completed[$id];
                $results[$id] = [
                    'name' => $result->getName(),
                    'output' => $result->getContent(),
                    'parts' => $result->getParts(),
                    'duration_ms' => 0,
                    'ok' => true,
                    'final' => false,
                    'input' => null,
                ];
            }
        }

        return $results;
    }

    /**
     * Ends a tool loop that stopped because the time budget was spent (ADR-0067).
     *
     * The top-level run asks the model once more without tools, which can end
     * after the budget by that request. If that request fails, or in a nested run,
     * the response is the text the model had so far, without its tool calls. A
     * cancellation is never swallowed.
     *
     * @param ChatResponse $response The last response, with the tool calls that were not answered.
     * @param Message[] $messages The conversation, ending with the tool results.
     * @param array<string, mixed> $options The chat options.
     * @param string $model The model.
     * @param string $requestId The request id.
     * @param CancellationToken|null $cancellationToken The token of the call.
     * @param RunContext $run The run.
     * @param bool $retried Whether the call already retried without a refused hint.
     * @param array<int, Usage|null> $requestUsages The usage of each request; the
     *        final request is added.
     *
     * @return ChatResponse The response, with finish reason ChatResponse::FINISH_TIME_LIMIT.
     */
    private function finishAfterTimeLimit(ChatResponse $response, array $messages, array $options, string $model, string $requestId, ?CancellationToken $cancellationToken, RunContext $run, bool &$retried, array &$requestUsages): ChatResponse {
        if ($run->getDepth() === 0) {
            try {
                $final = $this->runFinalSynthesis($messages, $options, $model, $requestId, $cancellationToken, $run, $retried, 'time limit reached');
                $requestUsages[] = $final->getUsage();

                return new ChatResponse($final->getMessage(), $final->getModel(), $final->getUsage(), ChatResponse::FINISH_TIME_LIMIT, $final->getRequestId());
            } catch (OperationCancelledException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $this->logWarning('The final request after the time limit failed, returning the text so far', [
                    'provider' => $this->getName(),
                    'model' => $model,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return new ChatResponse(
            new Message(Role::ASSISTANT, $response->getMessage()->getContent()),
            $response->getModel(),
            $response->getUsage(),
            ChatResponse::FINISH_TIME_LIMIT
        );
    }

    /**
     * Reports that the time budget is spent, once per run tree.
     *
     * @param RunContext $run The run that found it spent.
     */
    private function reportTimeLimit(RunContext $run): void {
        $stats = $run->getStats();

        if (!$stats->markTimeLimitReported()) {
            return;
        }

        $this->emitStatus($run, Status::TIME_LIMIT_REACHED, [
            'limit_seconds' => $stats->getTimeLimit(),
            'used_seconds' => $stats->getTimeUsed(),
            'scope' => $stats->getTimeScope()->value,
        ]);
    }

    /**
     * Runs the non-streaming final synthesis pass (ADR-0059).
     *
     * Issues one request with tools removed so the model produces a text answer
     * after the tool loop exhausted its iteration budget. Observability: emits a
     * FINAL_SYNTHESIS status, a log line, and a metric.
     *
     * @param Message[] $messages The conversation up to the last completed tool round.
     * @param array<string, mixed> $options The original chat options.
     * @param string $model The resolved model id (for observability).
     * @param string $requestId The current request id (for observability).
     * @param CancellationToken|null $cancellationToken The request's token, if any.
     *
     * @param bool $retried Whether the call already retried without a refused hint.
     *        Set to true when this request retries.
     * @param string $reason Why the pass runs, for the log line.
     *
     * @return ChatResponse The synthesized text response.
     */
    private function runFinalSynthesis(array $messages, array $options, string $model, string $requestId, ?CancellationToken $cancellationToken, RunContext $run, bool &$retried, string $reason = 'tool loop hit iteration cap'): ChatResponse {
        $cancellationToken?->throwIfCancelled();

        $synthMessages = $this->synthesisMessages($messages, $options);
        $synthOptions = $this->synthesisOptions($options);

        $this->emitStatus($run, Status::FINAL_SYNTHESIS, ['model' => $model]);
        $this->logInfo("Final synthesis pass ($reason)", [
            'provider' => $this->getName(),
            'model' => $model,
        ]);
        $this->emitMetric('request.final_synthesis', $this->buildBaseMetricData(
            $requestId,
            $this->getName(),
            $model
        ));

        $request = $this->buildChatRequest($synthMessages, $synthOptions)
            ->withCancellationToken($cancellationToken);
        [, $httpResponse] = $this->sendChatRequest(
            $request,
            fn (array $retryOptions): HttpRequest => $this->buildChatRequest($synthMessages, $retryOptions)
                ->withCancellationToken($cancellationToken),
            $synthOptions,
            $model,
            $run,
            $retried
        );
        $response = $this->parseChatResponse($httpResponse);
        $this->recordResponse($run, $response);

        return $response;
    }

    /**
     * Extracts the cancellation token from a request options array, if present.
     *
     * Centralises the lookup so every provider's request builder threads the
     * token onto its HttpRequest consistently (see ADR-0057).
     *
     * @param array<string, mixed> $options The chat/request options.
     *
     * @return CancellationToken|null The token under ChatOption::CANCELLATION_TOKEN,
     *         or null if absent.
     */
    protected function cancellationFrom(array $options): ?CancellationToken {
        $token = $options[ChatOption::CANCELLATION_TOKEN] ?? null;

        return $token instanceof CancellationToken ? $token : null;
    }

    /**
     * Sends an HTTP request using the configured HTTP client.
     *
     * @param HttpRequest $request The request to send.
     *
     * @return HttpResponse The response from the server.
     *
     * @throws HttpException If a transport error occurs.
     */
    protected function sendRequest(HttpRequest $request): HttpResponse {
        $this->logDebug('HTTP request', [
            'method' => $request->getMethod(),
            'url' => $request->getUrl(),
        ]);

        $response = $this->httpClient->send($request);

        $this->logDebug('HTTP response', [
            'status_code' => $response->getStatusCode(),
        ]);

        return $response;
    }

    /**
     * Validates provider configuration.
     *
     * Subclasses should override this to check for required options.
     *
     * @param array<string, mixed> $config The configuration to validate.
     *
     * @throws InvalidConfigException If configuration is invalid.
     */
    protected function validateConfig(array $config): void {
        // Default: no validation. Subclasses override.
    }
}
