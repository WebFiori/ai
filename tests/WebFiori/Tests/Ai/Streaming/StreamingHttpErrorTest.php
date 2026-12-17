<?php
namespace WebFiori\Tests\Ai\Streaming;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\Exception\AuthenticationException;
use WebFiori\Ai\Exception\ProviderException;
use WebFiori\Ai\Exception\RateLimitException;
use WebFiori\Ai\Exception\StreamingException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\AbstractClient;
use WebFiori\Ai\Provider\Anthropic\AnthropicClient;
use WebFiori\Ai\Provider\Anthropic\AnthropicClientConfig;
use WebFiori\Ai\Provider\Bedrock\ApiMethod;
use WebFiori\Ai\Provider\Bedrock\BedrockClient;
use WebFiori\Ai\Provider\Bedrock\BedrockClientConfig;
use WebFiori\Ai\Provider\Google\GoogleClient;
use WebFiori\Ai\Provider\Google\GoogleClientConfig;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Tool\Tool;

/**
 * An HTTP error response to a streaming request must be reported, not
 * swallowed (issue #231).
 */
class StreamingHttpErrorTest extends TestCase {
    /**
     * Every provider and API, with the error body it returns and a phrase of its message.
     *
     * @return array<string, array{0: callable(): AbstractClient, 1: string, 2: string}>
     */
    public static function providers(): array {
        $anthropic = json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => '`temperature` is deprecated for this model.']]);
        $openai = json_encode(['error' => ['message' => 'Unsupported parameter', 'type' => 'invalid_request_error', 'code' => 'unsupported_parameter', 'param' => 'temperature']]);
        $google = json_encode(['error' => ['code' => 400, 'message' => 'Bad temperature', 'status' => 'INVALID_ARGUMENT']]);
        $bedrock = json_encode(['message' => 'Bad request to Bedrock']);

        return [
            'openai' => [fn () => new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o')), $openai, 'Unsupported parameter'],
            'anthropic' => [fn () => new AnthropicClient(new AnthropicClientConfig(apiKey: 'k', model: 'claude-sonnet-5-5')), $anthropic, 'deprecated for this model'],
            'google generateContent' => [fn () => new GoogleClient(new GoogleClientConfig(model: 'gemini-2.5-flash', apiKey: 'k')), $google, 'Bad temperature'],
            'google interactions' => [fn () => new GoogleClient(new GoogleClientConfig(model: 'gemini-3.5-flash', apiKey: 'k')), $google, 'Bad temperature'],
            'bedrock converse' => [fn () => new BedrockClient(new BedrockClientConfig(region: 'us-east-1', model: 'anthropic.claude-3-5-sonnet-20241022-v2:0', apiKey: 'k', apiMethod: ApiMethod::CONVERSE)), $bedrock, 'Bad request to Bedrock'],
            'bedrock invoke' => [fn () => new BedrockClient(new BedrockClientConfig(region: 'us-east-1', model: 'anthropic.claude-3-5-sonnet-20241022-v2:0', apiKey: 'k', apiMethod: ApiMethod::INVOKE)), $bedrock, 'Bad request to Bedrock'],
        ];
    }

    public function testAnErrorInALaterTurnOfTheStreamingToolLoopIsReported(): void {
        $http = new FakeHttpClient();
        $http->addStreamingChunks([
            'data: '.json_encode(['model' => 'gpt-4o', 'choices' => [['delta' => ['role' => 'assistant', 'tool_calls' => [['index' => 0, 'id' => 'c1', 'function' => ['name' => 'lookup', 'arguments' => '{}']]]], 'finish_reason' => null]]])."\n\n",
            'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]])."\n\n",
            "data: [DONE]\n\n",
        ]);
        $http->addStreamingErrorResponse(new HttpResponse(500, [], json_encode(['error' => ['message' => 'server broke', 'type' => 'server_error']])));
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $tool = new Tool('lookup', 'Lookup', ['type' => 'object', 'properties' => new \stdClass()], fn (): string => 'ok');
        $error = null;
        $completed = false;

        $client->streamChat([new Message('user', 'hi')], function (): void
        {
        }, function () use (&$completed): void
        {
            $completed = true;
        }, function ($e) use (&$error): void
        {
            $error = $e;
        }, [ChatOption::TOOLS => [$tool], ChatOption::AUTO_EXECUTE_TOOLS => true]);

        $this->assertCount(2, $http->getRequests());
        $this->assertFalse($completed);
        $this->assertSame(500, $error->getPrevious()->getStatusCode());
        $this->assertStringContainsString('server broke', $error->getMessage());
    }

    public function testAProviderWhoseErrorHandlingThrowsNothingStillFails(): void {
        $http = new FakeHttpClient();
        $http->addStreamingErrorResponse(new HttpResponse(418, [], 'teapot'));
        $client = new class(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o')) extends OpenAIClient
        {
            protected function handleErrorResponse(HttpResponse $response): void {
            }
        };
        $client->setHttpClient($http);

        try {
            $client->streamChat([new Message('user', 'hi')], function (): void
            {
            });
            $this->fail('expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertSame('openai returned HTTP 418 to a streaming request.', $e->getMessage());
            $this->assertSame(418, $e->getStatusCode());
            $this->assertInstanceOf(\WebFiori\Ai\Exception\HttpErrorResponseException::class, $e->getPrevious());
            $this->assertSame('teapot', $e->getPrevious()->getResponse()->getBody());
        }
    }

    public function testASuccessfulStreamIsUnchanged(): void {
        $http = new FakeHttpClient();
        $http->addStreamingChunks([
            'data: '.json_encode(['model' => 'gpt-4o', 'choices' => [['delta' => ['role' => 'assistant', 'content' => 'Hello'], 'finish_reason' => null]]])."\n\n",
            'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]])."\n\n",
            "data: [DONE]\n\n",
        ]);
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);
        $text = '';
        $error = null;

        $client->streamChat([new Message('user', 'hi')], function (string $t) use (&$text): void
        {
            $text .= $t;
        }, null, function ($e) use (&$error): void
        {
            $error = $e;
        });

        $this->assertSame('Hello', $text);
        $this->assertNull($error);
    }

    public function testAuthenticationErrorsKeepTheirType(): void {
        $client = $this->client(
            fn () => new AnthropicClient(new AnthropicClientConfig(apiKey: 'k', model: 'claude-haiku-4-5')),
            new HttpResponse(401, [], json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]))
        );

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('invalid x-api-key');

        $client->streamChat([new Message('user', 'hi')], function (): void
        {
        });
    }

    #[DataProvider('providers')]
    public function testErrorGoesToOnErrorAsAStreamingExceptionWrappingTheProviderError(callable $factory, string $body, string $phrase): void {
        $client = $this->client($factory, new HttpResponse(400, [], $body));
        $tokens = [];
        $completed = false;
        $error = null;

        $client->streamChat(
            [new Message('user', 'hi')],
            function (string $token) use (&$tokens): void
            {
                $tokens[] = $token;
            },
            function () use (&$completed): void
            {
                $completed = true;
            },
            function ($e) use (&$error): void
            {
                $error = $e;
            }
        );

        $this->assertFalse($completed, 'an error must not be reported as a completed answer');
        $this->assertSame([], $tokens);
        $this->assertInstanceOf(StreamingException::class, $error);
        $this->assertInstanceOf(ProviderException::class, $error->getPrevious());
        $this->assertSame(400, $error->getPrevious()->getStatusCode());
        $this->assertStringContainsString($phrase, $error->getMessage());
    }

    public function testRateLimitErrorsKeepTheRetryAfterHeader(): void {
        $client = $this->client(
            fn () => new AnthropicClient(new AnthropicClientConfig(apiKey: 'k', model: 'claude-haiku-4-5')),
            new HttpResponse(429, ['retry-after' => '17'], json_encode(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'slow down']]))
        );
        $error = null;

        $client->streamChat([new Message('user', 'hi')], function (): void
        {
        }, null, function ($e) use (&$error): void
        {
            $error = $e;
        });

        $this->assertInstanceOf(RateLimitException::class, $error->getPrevious());
        $this->assertSame(17, $error->getPrevious()->getRetryAfterSeconds());
    }

    public function testTheStreamErrorMetricIsEmittedWithTheProviderMessage(): void {
        $metrics = [];
        $client = $this->client(
            fn () => new AnthropicClient(new AnthropicClientConfig(apiKey: 'k', model: 'claude-sonnet-5-5')),
            new HttpResponse(400, [], json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'refused']]))
        );
        $client->setMetricsCallback(function (string $event, array $data) use (&$metrics): void
        {
            $metrics[] = [$event, $data];
        });

        try {
            $client->streamChat([new Message('user', 'hi')], function (): void
            {
            });
        } catch (ProviderException $e) {
        }

        $errors = array_values(array_filter($metrics, fn ($m) => $m[0] === 'stream.error'));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('refused', $errors[0][1]['error']);
        $this->assertNotContains('stream.completed', array_column($metrics, 0));
    }

    #[DataProvider('providers')]
    public function testWithoutOnErrorTheProviderErrorIsThrown(callable $factory, string $body, string $phrase): void {
        $client = $this->client($factory, new HttpResponse(400, [], $body));
        $completed = false;

        try {
            $client->streamChat([new Message('user', 'hi')], function (): void
            {
            }, function () use (&$completed): void
            {
                $completed = true;
            });
            $this->fail('expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertStringContainsString($phrase, $e->getMessage());
            $this->assertFalse($completed);
        }
    }

    private function client(callable $factory, HttpResponse $error): AbstractClient {
        $http = new FakeHttpClient();
        $http->addStreamingErrorResponse($error);
        $client = $factory();
        $client->setHttpClient($http);

        return $client;
    }
}
