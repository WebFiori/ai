<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Tests\Ai\Exception;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WebFiori\Ai\Exception\ProviderException;
use WebFiori\Ai\Exception\UnsupportedParameterException;

/**
 * UnsupportedParameterException and the recognition of refused parameters in
 * provider error messages (ADR-0065, issue #209).
 */
class UnsupportedParameterExceptionTest extends TestCase {
    // ---- recognizing Claude's messages (Anthropic and Bedrock) -----------------------

    /**
     * @return array<string, array{0: string, 1: string[], 2: string}>
     */
    public static function claudeMessages(): array {
        return [
            'deprecated (captured live)' => ['`temperature` is deprecated for this model.', ['temperature'], 'unsupported'],
            'deprecated top_k' => ['`top_k` is deprecated for this model.', ['top_k'], 'unsupported'],
            'conflict (captured live)' => ['`temperature` and `top_p` cannot both be specified for this model. Please use only one.', ['temperature', 'top_p'], 'conflict'],
            'extra input (captured live)' => ['frequency_penalty: Extra inputs are not permitted', ['frequency_penalty'], 'unsupported'],
            'inside a Bedrock message' => ['The model returned the following errors: `temperature` is deprecated for this model.', ['temperature'], 'unsupported'],
            'stop_sequences is the stop option' => ['stop_sequences: Extra inputs are not permitted', ['stop'], 'unsupported'],
            'stop_sequences in a conflict' => ['`stop_sequences` and `top_p` cannot both be specified for this model.', ['stop', 'top_p'], 'conflict'],
            'deprecated stop_sequences' => ['`stop_sequences` is deprecated for this model.', ['stop'], 'unsupported'],
        ];
    }

    // ---- recognizing Gemini errors ---------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function geminiMessages(): array {
        return [
            'temperature (captured live)' => ['Unable to submit request because it has a temperature value of 5 but the supported range is from 0 (inclusive) to 2.0001 (exclusive). Update the value and try again.', 'temperature'],
            'topP (captured live)' => ['Unable to submit request because it has a topP value of 3 but the supported range is from 0 (inclusive) to 1 (inclusive). Update the value and try again.', 'top_p'],
            'topK' => ['Unable to submit request because it has a topK value of 0 but the supported range is from 1 (inclusive) to 41 (exclusive).', 'top_k'],
            'maxOutputTokens' => ['Unable to submit request because it has a maxOutputTokens value of 900000 but the supported range is from 1 (inclusive) to 65537 (exclusive).', 'max_tokens'],
            'presencePenalty' => ['Unable to submit request because it has a presencePenalty value of 9 but the supported range is from -2 (inclusive) to 2 (exclusive).', 'presence_penalty'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function otherMessages(): array {
        return [
            'max tokens' => ['max_tokens: Field required'],
            'nested field' => ['messages.0.content.0.foo: Extra inputs are not permitted'],
            'model not found' => ['model: claude-x not found'],
            'empty' => [''],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function otherOpenAIErrors(): array {
        return [
            'other code' => [['param' => 'model', 'code' => 'model_not_found']],
            'no param' => [['param' => null, 'code' => 'unsupported_parameter']],
            'empty param' => [['param' => '', 'code' => 'unsupported_value']],
            'no code' => [['param' => 'temperature']],
        ];
    }

    public function testAnUnknownReasonIsRejected(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maybe');

        new UnsupportedParameterException('x', 400, null, 'openai', ['temperature'], 'maybe');
    }

    public function testAParameterIsRequired(): void {
        $this->expectException(\InvalidArgumentException::class);

        new UnsupportedParameterException('x', 400, null, 'openai', [], UnsupportedParameterException::REASON_UNSUPPORTED);
    }

    /**
     * @param string[] $parameters
     */
    #[DataProvider('claudeMessages')]
    public function testClaudeMessagesAreRecognized(string $message, array $parameters, string $reason): void {
        $e = UnsupportedParameterException::fromClaudeMessage($message, 400, 'invalid_request_error', 'Anthropic API error: '.$message, 'anthropic');

        $this->assertNotNull($e);
        $this->assertSame($parameters, $e->getParameters());
        $this->assertSame($reason, $e->getReason());
        $this->assertSame('Anthropic API error: '.$message, $e->getMessage(), 'the message is the one the provider error had before');
        $this->assertSame('anthropic', $e->getProvider());
        $this->assertSame(400, $e->getStatusCode());
        $this->assertSame('invalid_request_error', $e->getProviderErrorCode());
    }

    #[DataProvider('geminiMessages')]
    public function testGeminiRangeErrorsAreRecognized(string $message, string $parameter): void {
        $e = UnsupportedParameterException::fromGoogleError($message, 'INVALID_ARGUMENT', 400);

        $this->assertSame([$parameter], $e->getParameters());
        $this->assertSame('out_of_range', $e->getReason());
        $this->assertSame('google', $e->getProvider());
        $this->assertSame('INVALID_ARGUMENT', $e->getProviderErrorCode());
        $this->assertSame($message, $e->getMessage());
    }
    // ---- the exception ------------------------------------------------------------

    public function testGettersReturnWhatWasGiven(): void {
        $previous = new \RuntimeException('cause');
        $e = new UnsupportedParameterException('refused', 400, 'invalid_request_error', 'anthropic', ['temperature', 'top_p'], UnsupportedParameterException::REASON_CONFLICT, 'claude-haiku-4-5', $previous);

        $this->assertInstanceOf(ProviderException::class, $e, 'existing catch (ProviderException) blocks keep working');
        $this->assertSame('refused', $e->getMessage());
        $this->assertSame(400, $e->getStatusCode());
        $this->assertSame('invalid_request_error', $e->getProviderErrorCode());
        $this->assertSame('anthropic', $e->getProvider());
        $this->assertSame(['temperature', 'top_p'], $e->getParameters());
        $this->assertSame('temperature', $e->getParameter(), 'the first refused parameter');
        $this->assertSame('conflict', $e->getReason());
        $this->assertSame('claude-haiku-4-5', $e->getModel());
        $this->assertSame($previous, $e->getPrevious());
    }

    public function testModelDefaultsToNull(): void {
        $e = new UnsupportedParameterException('x', 400, null, 'openai', ['temperature'], UnsupportedParameterException::REASON_UNSUPPORTED);

        $this->assertNull($e->getModel());
        $this->assertNull($e->getPrevious());
    }

    public function testOpenAIMaxCompletionTokensIsReportedAsMaxTokens(): void {
        $e = UnsupportedParameterException::fromOpenAIError(['param' => 'max_completion_tokens', 'code' => 'unsupported_parameter'], 400, 'm');

        $this->assertSame(['max_tokens'], $e->getParameters());
    }

    // ---- recognizing OpenAI errors ---------------------------------------------------

    public function testOpenAIUnsupportedParameterIsRecognized(): void {
        $e = UnsupportedParameterException::fromOpenAIError(['message' => "Unsupported parameter: 'temperature' is not supported with this model.", 'type' => 'invalid_request_error', 'param' => 'temperature', 'code' => 'unsupported_parameter'], 400, 'OpenAI: refused');

        $this->assertSame(['temperature'], $e->getParameters());
        $this->assertSame('unsupported', $e->getReason());
        $this->assertSame('openai', $e->getProvider());
        $this->assertSame('unsupported_parameter', $e->getProviderErrorCode());
        $this->assertSame('OpenAI: refused', $e->getMessage());
    }

    public function testOpenAIUnsupportedValueIsRecognized(): void {
        $e = UnsupportedParameterException::fromOpenAIError(['param' => 'temperature', 'code' => 'unsupported_value'], 400, 'm');

        $this->assertSame('unsupported_value', $e->getReason());
    }

    #[DataProvider('otherMessages')]
    public function testOtherClaudeMessagesAreNotRecognized(string $message): void {
        $this->assertNull(UnsupportedParameterException::fromClaudeMessage($message, 400, null, $message, 'anthropic'));
    }

    public function testOtherGeminiErrorsAreNotRecognized(): void {
        $this->assertNull(UnsupportedParameterException::fromGoogleError('Request contains an invalid argument.', 'INVALID_ARGUMENT', 400));
        $this->assertNull(UnsupportedParameterException::fromGoogleError('it has a temperature value of 5 but the supported range is 0 to 2', 'PERMISSION_DENIED', 400), 'only INVALID_ARGUMENT');
    }

    /**
     * @param array<string, mixed> $error
     */
    #[DataProvider('otherOpenAIErrors')]
    public function testOtherOpenAIErrorsAreNotRecognized(array $error): void {
        $this->assertNull(UnsupportedParameterException::fromOpenAIError($error, 400, 'm'));
    }

    public function testReasonConstants(): void {
        $this->assertSame('conflict', UnsupportedParameterException::REASON_CONFLICT);
        $this->assertSame('out_of_range', UnsupportedParameterException::REASON_OUT_OF_RANGE);
        $this->assertSame('unsupported', UnsupportedParameterException::REASON_UNSUPPORTED);
        $this->assertSame('unsupported_value', UnsupportedParameterException::REASON_UNSUPPORTED_VALUE);
    }

    public function testWithModelReturnsACopyAndKeepsEverythingElse(): void {
        $e = new UnsupportedParameterException('x', 400, 'code', 'openai', ['temperature'], UnsupportedParameterException::REASON_UNSUPPORTED_VALUE);

        $copy = $e->withModel('gpt-5');

        $this->assertNotSame($e, $copy);
        $this->assertNull($e->getModel(), 'the original is not changed');
        $this->assertSame('gpt-5', $copy->getModel());
        $this->assertSame('x', $copy->getMessage());
        $this->assertSame(400, $copy->getStatusCode());
        $this->assertSame('code', $copy->getProviderErrorCode());
        $this->assertSame('openai', $copy->getProvider());
        $this->assertSame(['temperature'], $copy->getParameters());
        $this->assertSame('unsupported_value', $copy->getReason());
        $this->assertSame($e, $copy->getPrevious(), 'the copy points at the original');
    }
}
