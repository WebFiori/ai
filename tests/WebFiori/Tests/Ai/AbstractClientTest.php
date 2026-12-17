<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Tests\Ai;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\EmbeddingResponse;
use WebFiori\Ai\Exception\AuthenticationException;
use WebFiori\Ai\Exception\InvalidConfigException;
use WebFiori\Ai\Exception\ProviderException;
use WebFiori\Ai\Exception\RateLimitException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpRequest;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\ImageRequest;
use WebFiori\Ai\ImageResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\AbstractClient;
use WebFiori\Ai\Provider\ClientConfig;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Temperature\FixedTemperatureStrategy;
use WebFiori\Ai\Usage;

/**
 * Unit tests for AbstractClient using a concrete test implementation.
 *
 * @author Ibrahim
 */
class AbstractClientTest extends TestCase {
    /**
     * @test
     */
    public function testChatLogsRequestAndResponse() {
        $client = new FakeHttpClient();
        $client->addResponse(new HttpResponse(200, [], json_encode([
            'content' => 'Hello!',
            'model' => 'test-model',
            'prompt_tokens' => 10,
            'completion_tokens' => 5,
        ])));

        $provider = $this->createTestProvider(['model' => 'test-model']);
        $provider->setHttpClient($client);

        $logs = [];
        $provider->setLogCallback(function (string $level, string $message, array $context) use (&$logs) {
            $logs[] = ['level' => $level, 'message' => $message, 'context' => $context];
        });

        $response = $provider->chat([new Message('user', 'Hi')]);

        $this->assertEquals('Hello!', $response->getMessage()->getContent());
        $this->assertEquals('test-model', $response->getModel());
        $this->assertEquals(10, $response->getUsage()->getPromptTokens());
        $this->assertEquals(5, $response->getUsage()->getCompletionTokens());
        $this->assertEquals(15, $response->getUsage()->getTotalTokens());

        // Verify logging occurred
        $infoLogs = array_filter($logs, fn($l) => $l['level'] === 'info');
        $this->assertGreaterThanOrEqual(2, count($infoLogs));
    }

    /**
     * @test
     */
    public function testChatSendsCorrectRequest() {
        $client = new FakeHttpClient();
        $client->addResponse(new HttpResponse(200, [], json_encode([
            'content' => 'Response',
            'model' => 'test-model',
            'prompt_tokens' => 5,
            'completion_tokens' => 3,
        ])));

        $provider = $this->createTestProvider(['model' => 'test-model']);
        $provider->setHttpClient($client);

        $messages = [
            new Message('system', 'You are helpful.'),
            new Message('user', 'Hello'),
        ];

        $provider->chat($messages, ['temperature' => 0.5]);

        $lastRequest = $client->getLastRequest();
        $this->assertNotNull($lastRequest);
        $this->assertEquals('POST', $lastRequest->getMethod());

        $body = json_decode($lastRequest->getBody(), true);
        $this->assertEquals('test-model', $body['model']);
        $this->assertEquals(0.5, $body['temperature']);
        $this->assertCount(2, $body['messages']);
    }

    /**
     * @test
     */
    public function testChatWithModelOverride() {
        $client = new FakeHttpClient();
        $client->addResponse(new HttpResponse(200, [], json_encode([
            'content' => 'OK',
            'model' => 'override-model',
            'prompt_tokens' => 1,
            'completion_tokens' => 1,
        ])));

        $provider = $this->createTestProvider(['model' => 'default-model']);
        $provider->setHttpClient($client);

        $provider->chat([new Message('user', 'Hi')], ['model' => 'override-model']);

        $body = json_decode($client->getLastRequest()->getBody(), true);
        $this->assertEquals('override-model', $body['model']);
    }

    /**
     * @test
     */
    public function testGetConfig() {
        $provider = $this->createTestProvider([
            'model' => 'gpt-4o',
            'api_key' => 'sk-test',
        ]);

        $this->assertEquals('gpt-4o', $provider->getConfig('model'));
        $this->assertEquals('sk-test', $provider->getConfig('api_key'));
        $this->assertNull($provider->getConfig('missing'));
        $this->assertEquals('default', $provider->getConfig('missing', 'default'));
    }

    /**
     * @test
     */
    public function testHandleAuthenticationError() {
        $client = new FakeHttpClient();
        $client->addResponse(new HttpResponse(401, [], json_encode([
            'error' => 'Invalid API key',
        ])));

        $provider = $this->createTestProvider(['model' => 'test']);
        $provider->setHttpClient($client);

        $this->expectException(AuthenticationException::class);
        $provider->chat([new Message('user', 'Hi')]);
    }

    /**
     * @test
     */
    public function testHandleProviderError() {
        $client = new FakeHttpClient();
        $client->addResponse(new HttpResponse(500, [], json_encode([
            'error' => 'Internal server error',
        ])));

        $provider = $this->createTestProvider(['model' => 'test']);
        $provider->setHttpClient($client);

        $this->expectException(ProviderException::class);
        $provider->chat([new Message('user', 'Hi')]);
    }

    /**
     * @test
     */
    public function testHandleRateLimitError() {
        $client = new FakeHttpClient();
        $client->addResponse(new HttpResponse(429, ['Retry-After' => '30'], json_encode([
            'error' => 'Rate limit exceeded',
        ])));

        $provider = $this->createTestProvider(['model' => 'test']);
        $provider->setHttpClient($client);

        try {
            $provider->chat([new Message('user', 'Hi')]);
            $this->fail('Expected RateLimitException');
        } catch (RateLimitException $e) {
            $this->assertEquals(30, $e->getRetryAfterSeconds());
        }
    }

    /**
     * @test
     */
    public function testSetHttpClient() {
        $provider = $this->createTestProvider(['model' => 'test']);
        $client = new FakeHttpClient();
        $provider->setHttpClient($client);

        $this->assertSame($client, $provider->getHttpClient());
    }

    /**
     * @test
     */
    public function testTemperatureStrategyAppliesWhenNoExplicitTemperature() {
        $client = new FakeHttpClient();
        $client->addResponse(new HttpResponse(200, [], json_encode([
            'content' => 'OK',
            'model' => 'test-model',
            'prompt_tokens' => 1,
            'completion_tokens' => 1,
        ])));

        $provider = $this->createTestProvider(['model' => 'test-model']);
        $provider->setHttpClient($client);
        $provider->setTemperatureStrategy(new FixedTemperatureStrategy(0.4));

        $provider->chat([new Message('user', 'Hi')]);

        $body = json_decode($client->getLastRequest()->getBody(), true);
        $this->assertEquals(0.4, $body['temperature']);
    }

    /**
     * @test
     */
    public function testTemperatureStrategySkippedWhenExplicitTemperatureSet() {
        $client = new FakeHttpClient();
        $client->addResponse(new HttpResponse(200, [], json_encode([
            'content' => 'OK',
            'model' => 'test-model',
            'prompt_tokens' => 1,
            'completion_tokens' => 1,
        ])));

        $provider = $this->createTestProvider(['model' => 'test-model']);
        $provider->setHttpClient($client);
        $provider->setTemperatureStrategy(new FixedTemperatureStrategy(0.4));

        $provider->chat([new Message('user', 'Hi')], ['temperature' => 0.8]);

        $body = json_decode($client->getLastRequest()->getBody(), true);
        $this->assertEquals(0.8, $body['temperature']);
    }

    /**
     * @test
     */
    public function testNoTemperatureStrategyByDefault() {
        $provider = $this->createTestProvider(['model' => 'test-model']);
        $this->assertNull($provider->getTemperatureStrategy());
    }

    /**
     * @test
     */
    public function testSetAndGetTemperatureStrategy() {
        $provider = $this->createTestProvider(['model' => 'test-model']);
        $strategy = new FixedTemperatureStrategy(0.7);

        $provider->setTemperatureStrategy($strategy);

        $this->assertSame($strategy, $provider->getTemperatureStrategy());
    }

    /**
     * @test
     */
    public function testSetTemperatureStrategyToNull() {
        $provider = $this->createTestProvider(['model' => 'test-model']);
        $strategy = new FixedTemperatureStrategy(0.5);

        $provider->setTemperatureStrategy($strategy);
        $this->assertSame($strategy, $provider->getTemperatureStrategy());

        $provider->setTemperatureStrategy(null);
        $this->assertNull($provider->getTemperatureStrategy());
    }

    // ---- dropOptions (issue #210, ADR-0065) ------------------------------------------

    /**
     * @test
     */
    public function testDropOptionsDefaultToNoneForEveryProviderConfig() {
        foreach ($this->providerConfigs([]) as $name => $config) {
            $this->assertSame([], $config->dropOptions, $name);
            $this->assertSame([], $config->getDropOptionsFor('any-model'), $name);
        }
    }

    /**
     * @test
     */
    public function testAListAppliesToEveryModelOfEveryProviderConfig() {
        foreach ($this->providerConfigs(['temperature', 'top_p']) as $name => $config) {
            $this->assertSame(['temperature', 'top_p'], $config->getDropOptionsFor('model-a'), $name);
            $this->assertSame(['temperature', 'top_p'], $config->getDropOptionsFor('model-b'), $name);
        }
    }

    /**
     * @test
     */
    public function testAMapAppliesOnlyToTheNamedModel() {
        $config = new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o', dropOptions: [
            'o3' => ['temperature', 'top_p'],
            'gpt-5' => ['temperature'],
        ]);

        $this->assertSame(['temperature', 'top_p'], $config->getDropOptionsFor('o3'));
        $this->assertSame(['temperature'], $config->getDropOptionsFor('gpt-5'));
        $this->assertSame([], $config->getDropOptionsFor('gpt-4o'));
    }

    /**
     * @test
     */
    public function testInvalidDropOptionsAreRejected() {
        $invalid = [
            'non-string item in a list' => ['temperature', 5],
            'empty item in a list' => [''],
            'mixed list and map' => ['temperature', 'o3' => ['top_p']],
            'map value is not a list' => ['o3' => 'temperature'],
            'map value with a non-string' => ['o3' => ['temperature', 1]],
            'map value that is a map' => ['o3' => ['a' => 'temperature']],
            'empty model name' => ['' => ['temperature']],
        ];

        foreach ($invalid as $case => $dropOptions) {
            try {
                new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o', dropOptions: $dropOptions);
                $this->fail("expected InvalidConfigException: $case");
            } catch (InvalidConfigException $e) {
                $this->assertSame('dropOptions', $e->getOptionName(), $case);
            }
        }
    }

    /**
     * @test
     */
    public function testDroppedOptionsAreNotSentAndOthersAre() {
        [$client, $http, $logs] = $this->openAI(['temperature', 'top_p']);

        $client->chat([new Message('user', 'Hi')], ['temperature' => 0.2, 'top_p' => 0.9, 'max_tokens' => 50]);

        $body = json_decode($http->getLastRequest()->getBody(), true);
        $this->assertArrayNotHasKey('temperature', $body);
        $this->assertArrayNotHasKey('top_p', $body);
        $this->assertSame(50, $body['max_tokens'], 'options that are not listed are still sent');
        $dropped = array_values(array_filter($logs->getArrayCopy(), fn ($l) => $l[1] === 'Option dropped by config'));
        $this->assertCount(1, $dropped, 'logged once per call');
        $this->assertSame('debug', $dropped[0][0]);
        $this->assertSame(['temperature', 'top_p'], $dropped[0][2]['options']);
        $this->assertSame('gpt-4o', $dropped[0][2]['model']);
    }

    /**
     * @test
     */
    public function testNothingIsLoggedWhenNoListedOptionWasPassed() {
        [$client, $http, $logs] = $this->openAI(['temperature']);

        $client->chat([new Message('user', 'Hi')], ['max_tokens' => 50]);

        $this->assertSame([], array_filter($logs->getArrayCopy(), fn ($l) => $l[1] === 'Option dropped by config'));
    }

    /**
     * @test
     */
    public function testTheMapIsMatchedAgainstTheModelOfTheCall() {
        [$client, $http] = $this->openAI(['o3' => ['temperature']]);

        $client->chat([new Message('user', 'Hi')], ['temperature' => 0.2]);
        $this->assertSame(0.2, json_decode($http->getLastRequest()->getBody(), true)['temperature'], 'the default model gpt-4o is not listed');

        $client->chat([new Message('user', 'Hi')], ['temperature' => 0.2, 'model' => 'o3']);
        $this->assertArrayNotHasKey('temperature', json_decode($http->getLastRequest()->getBody(), true), 'the call switched to o3');
    }

    /**
     * @test
     */
    public function testTheMapIsMatchedAfterModelAliasesAreResolved() {
        [$client, $http] = $this->openAI(['o3' => ['temperature']]);
        $client->setModelAliases(new \WebFiori\Ai\ModelAliases(['reasoning' => 'o3']));

        $client->chat([new Message('user', 'Hi')], ['temperature' => 0.2, 'model' => 'reasoning']);

        $body = json_decode($http->getLastRequest()->getBody(), true);
        $this->assertSame('o3', $body['model']);
        $this->assertArrayNotHasKey('temperature', $body);
    }

    /**
     * @test
     */
    public function testDroppedOptionsStayDroppedInEveryToolLoopRequestAndTheSynthesis() {
        [$client, $http] = $this->openAI(['temperature'], [
            $this->openAIToolCall(), $this->openAIToolCall(), $this->openAIText('done'),
        ]);
        $tool = new \WebFiori\Ai\Tool\Tool('lookup', 'Lookup', ['type' => 'object', 'properties' => new \stdClass()], fn (): string => 'ok');

        $client->chat([new Message('user', 'Hi')], [
            'temperature' => 0.2,
            'tools' => [$tool],
            'auto_execute_tools' => true,
            'max_tool_iterations' => 1,
            'final_synthesis_on_max_iterations' => true,
        ]);

        $this->assertCount(3, $http->getRequests());
        foreach ($http->getRequests() as $i => $request) {
            $this->assertArrayNotHasKey('temperature', json_decode($request->getBody(), true), "request $i");
        }
    }

    /**
     * @test
     */
    public function testDroppedOptionsAreNotSentWhenStreaming() {
        $http = new FakeHttpClient();
        $http->addStreamingChunks([
            'data: '.json_encode(['model' => 'gpt-4o', 'choices' => [['delta' => ['content' => 'ok'], 'finish_reason' => 'stop']]])."\n\n",
            "data: [DONE]\n\n",
        ]);
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o', dropOptions: ['temperature']));
        $client->setHttpClient($http);

        $client->streamChat([new Message('user', 'Hi')], function () {
        }, null, null, ['temperature' => 0.2, 'max_tokens' => 9]);

        $body = json_decode($http->getLastRequest()->getBody(), true);
        $this->assertArrayNotHasKey('temperature', $body);
        $this->assertSame(9, $body['max_tokens']);
    }

    /**
     * @return array<string, ClientConfig>
     */
    private function providerConfigs(array $dropOptions): array {
        return [
            'openai' => new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o', dropOptions: $dropOptions),
            'anthropic' => new \WebFiori\Ai\Provider\Anthropic\AnthropicClientConfig(apiKey: 'k', dropOptions: $dropOptions),
            'google' => new \WebFiori\Ai\Provider\Google\GoogleClientConfig(model: 'gemini-2.5-flash', apiKey: 'k', dropOptions: $dropOptions),
            'bedrock' => new \WebFiori\Ai\Provider\Bedrock\BedrockClientConfig(region: 'us-east-1', model: 'm', apiKey: 'k', dropOptions: $dropOptions),
        ];
    }

    /**
     * @param HttpResponse[]|null $responses
     *
     * @return array{0: OpenAIClient, 1: FakeHttpClient, 2: array}
     */
    private function openAI(array $dropOptions, ?array $responses = null): array {
        $http = new FakeHttpClient();

        foreach ($responses ?? [$this->openAIText('ok'), $this->openAIText('ok')] as $response) {
            $http->addResponse($response);
        }
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o', dropOptions: $dropOptions));
        $client->setHttpClient($http);
        $logs = new \ArrayObject();
        $client->setLogCallback(function (string $level, string $message, array $context) use ($logs) {
            $logs[] = [$level, $message, $context];
        });

        return [$client, $http, $logs];
    }

    private function openAIText(string $text): HttpResponse {
        return new HttpResponse(200, [], json_encode(['model' => 'gpt-4o', 'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']]]));
    }

    private function openAIToolCall(): HttpResponse {
        return new HttpResponse(200, [], json_encode(['model' => 'gpt-4o', 'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{}']]]], 'finish_reason' => 'tool_calls']]]));
    }

    /**
     * Creates a minimal concrete provider implementation for testing.
     *
     * @param array<string, mixed> $config Provider configuration.
     *
     * @return AbstractClient A concrete test provider instance.
     */
    private function createTestProvider(array $config): AbstractClient {
        // Build a minimal typed config from the array for testing
        $testConfig = new class($config) extends ClientConfig {
            public function __construct(private array $data) {
                parent::__construct($data['model'] ?? 'test-model');
            }

            public function toArray(): array {
                return $this->data;
            }
        };

        return new class($testConfig) extends AbstractClient {
            public function getName(): string {
                return 'test';
            }

            protected function buildChatRequest(array $messages, array $options): HttpRequest {
                $model = $options['model'] ?? $this->getConfig('model');
                $body = [
                    'model' => $model,
                    'messages' => array_map(fn(Message $m) => [
                        'role' => $m->getRole(),
                        'content' => $m->getContent(),
                    ], $messages),
                ];

                if (isset($options['temperature'])) {
                    $body['temperature'] = $options['temperature'];
                }

                return new HttpRequest(
                    'POST',
                    'https://api.test.com/v1/chat',
                    ['Content-Type' => 'application/json'],
                    json_encode($body)
                );
            }

            protected function buildEmbedRequest(string|array $input, array $options): HttpRequest {
                return new HttpRequest('POST', 'https://api.test.com/v1/embed');
            }

            protected function buildImageRequest(ImageRequest $request): HttpRequest {
                return new HttpRequest('POST', 'https://api.test.com/v1/images');
            }

            protected function buildStreamChatRequest(array $messages, array $options): HttpRequest {
                return new HttpRequest('POST', 'https://api.test.com/v1/chat');
            }

            protected function doStreamChat(
                HttpRequest $request,
                callable $onToken,
                ?callable $onComplete,
                ?callable $onError
            ): void {
            }

            protected function handleErrorResponse(HttpResponse $response): void {
                $status = $response->getStatusCode();

                if ($status >= 200 && $status < 300) {
                    return;
                }

                if ($status === 401 || $status === 403) {
                    throw new \WebFiori\Ai\Exception\AuthenticationException(
                        'Authentication failed',
                        $status
                    );
                }

                if ($status === 429) {
                    $retryAfter = $response->getHeader('Retry-After');

                    throw new \WebFiori\Ai\Exception\RateLimitException(
                        'Rate limit exceeded',
                        $retryAfter !== null ? (int) $retryAfter : null
                    );
                }

                throw new \WebFiori\Ai\Exception\ProviderException(
                    'Provider error',
                    $status
                );
            }

            protected function parseChatResponse(HttpResponse $response): ChatResponse {
                $data = $response->getJson();

                return new ChatResponse(
                    new Message('assistant', $data['content']),
                    $data['model'],
                    new \WebFiori\Ai\Usage($data['prompt_tokens'], $data['completion_tokens']),
                    'stop'
                );
            }

            protected function parseEmbedResponse(HttpResponse $response): EmbeddingResponse {
                return new EmbeddingResponse([[0.1, 0.2]], 'test-model');
            }

            protected function parseImageResponse(HttpResponse $response): ImageResponse {
                return new ImageResponse([], 'test-model');
            }

            public function healthCheck(int $timeout = 5): \WebFiori\Ai\HealthCheckResult {
                return \WebFiori\Ai\HealthCheckResult::success(1, 'test');
            }
        };
    }
}
