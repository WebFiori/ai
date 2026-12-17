<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai\Exception;

/**
 * Thrown when a provider rejects a request because of a parameter the model
 * refuses: a parameter it does not accept, a value it does not accept, a value
 * outside the allowed range, or two parameters that cannot be sent together.
 *
 * It extends {@see ProviderException}, so existing handlers keep working.
 * Parameter names are reported as {@see \WebFiori\Ai\ChatOption} keys, so they
 * can be compared with the options of the call. A provider error that does not
 * clearly name the parameter stays a plain ProviderException. See ADR-0065.
 *
 * @author Ibrahim
 */
class UnsupportedParameterException extends ProviderException {
    /**
     * Two parameters cannot be sent together.
     */
    public const REASON_CONFLICT = 'conflict';
    /**
     * The value is outside the allowed range.
     */
    public const REASON_OUT_OF_RANGE = 'out_of_range';
    /**
     * The model does not accept the parameter.
     */
    public const REASON_UNSUPPORTED = 'unsupported';
    /**
     * The model accepts the parameter, but not this value.
     */
    public const REASON_UNSUPPORTED_VALUE = 'unsupported_value';

    /**
     * Claude field names that differ from the ChatOption keys.
     *
     * @var array<string, string>
     */
    private const CLAUDE_NAMES = [
        'stop_sequences' => 'stop',
    ];

    /**
     * Gemini field names that differ from the ChatOption keys.
     *
     * @var array<string, string>
     */
    private const GOOGLE_NAMES = [
        'frequencyPenalty' => 'frequency_penalty',
        'maxOutputTokens' => 'max_tokens',
        'presencePenalty' => 'presence_penalty',
        'topK' => 'top_k',
        'topP' => 'top_p',
    ];

    /**
     * OpenAI parameter names that differ from the ChatOption keys.
     *
     * @var array<string, string>
     */
    private const OPENAI_NAMES = [
        'max_completion_tokens' => 'max_tokens',
    ];

    /**
     * The model the request was sent to, if known.
     *
     * @var string|null
     */
    private ?string $model;

    /**
     * The refused parameters, as ChatOption keys, in the order the provider named them.
     *
     * @var string[]
     */
    private array $parameters;

    /**
     * The provider name (for example 'anthropic').
     *
     * @var string
     */
    private string $provider;

    /**
     * Why the parameters were refused: one of the REASON_* constants.
     *
     * @var string
     */
    private string $reason;

    /**
     * Creates a new UnsupportedParameterException instance.
     *
     * @param string $message A description of the error, usually the provider's message.
     * @param int $statusCode The HTTP status code returned by the provider.
     * @param string|null $providerErrorCode The provider-specific error code.
     * @param string $provider The provider name.
     * @param string[] $parameters The refused parameters, as ChatOption keys. At least one.
     * @param string $reason One of the REASON_* constants.
     * @param string|null $model The model the request was sent to, if known.
     * @param \Throwable|null $previous The previous exception, if any.
     *
     * @throws \InvalidArgumentException If no parameter is given or the reason is unknown.
     */
    public function __construct(
        string $message,
        int $statusCode,
        ?string $providerErrorCode,
        string $provider,
        array $parameters,
        string $reason,
        ?string $model = null,
        ?\Throwable $previous = null
    ) {
        if (count($parameters) === 0) {
            throw new \InvalidArgumentException('UnsupportedParameterException needs at least one parameter.');
        }

        if (!in_array($reason, [self::REASON_CONFLICT, self::REASON_OUT_OF_RANGE, self::REASON_UNSUPPORTED, self::REASON_UNSUPPORTED_VALUE], true)) {
            throw new \InvalidArgumentException("Unknown reason '$reason' for UnsupportedParameterException.");
        }

        parent::__construct($message, $statusCode, $providerErrorCode, $previous);
        $this->provider = $provider;
        $this->parameters = array_values($parameters);
        $this->reason = $reason;
        $this->model = $model;
    }

    /**
     * Recognizes a refused parameter in a Claude error message.
     *
     * Used for the Anthropic API and for Claude on Bedrock, which passes the
     * message through. Recognized forms (captured from the API):
     * - "`x` is deprecated for this model." (reason unsupported)
     * - "`x` and `y` cannot both be specified ..." (reason conflict)
     * - "x: Extra inputs are not permitted" for a top-level field (reason unsupported)
     *
     * Claude's `stop_sequences` is reported as the `stop` option.
     *
     * @param string $providerMessage The message of the provider error.
     * @param int $statusCode The HTTP status code.
     * @param string|null $providerErrorCode The provider error code.
     * @param string $message The message of the exception.
     * @param string $provider The provider name.
     *
     * @return self|null The exception, or null when no refused parameter is recognized.
     */
    public static function fromClaudeMessage(string $providerMessage, int $statusCode, ?string $providerErrorCode, string $message, string $provider): ?self {
        $name = fn (string $field): string => self::CLAUDE_NAMES[$field] ?? $field;

        if (preg_match('/`(\w+)` and `(\w+)` cannot both be specified/', $providerMessage, $m) === 1) {
            return new self($message, $statusCode, $providerErrorCode, $provider, [$name($m[1]), $name($m[2])], self::REASON_CONFLICT);
        }

        if (preg_match('/`(\w+)` is deprecated for this model/', $providerMessage, $m) === 1) {
            return new self($message, $statusCode, $providerErrorCode, $provider, [$name($m[1])], self::REASON_UNSUPPORTED);
        }

        if (preg_match('/(?:^|\s)(\w+): Extra inputs are not permitted/', $providerMessage, $m) === 1) {
            return new self($message, $statusCode, $providerErrorCode, $provider, [$name($m[1])], self::REASON_UNSUPPORTED);
        }

        return null;
    }

    /**
     * Recognizes a refused parameter in a Gemini error.
     *
     * Recognized form (captured from Vertex AI): an `INVALID_ARGUMENT` error whose
     * message says "has a x value of ... but the supported range is" (reason
     * out_of_range). Gemini's field names are mapped to ChatOption keys.
     *
     * @param string $providerMessage The message of the provider error.
     * @param string|null $providerErrorCode The provider status, for example 'INVALID_ARGUMENT'.
     * @param int $statusCode The HTTP status code.
     *
     * @return self|null The exception, or null when no refused parameter is recognized.
     */
    public static function fromGoogleError(string $providerMessage, ?string $providerErrorCode, int $statusCode): ?self {
        if ($providerErrorCode !== 'INVALID_ARGUMENT'
            || preg_match('/has an? (\w+) value of .+ but the supported range is/', $providerMessage, $m) !== 1
        ) {
            return null;
        }

        return new self($providerMessage, $statusCode, $providerErrorCode, 'google', [self::GOOGLE_NAMES[$m[1]] ?? $m[1]], self::REASON_OUT_OF_RANGE);
    }

    /**
     * Recognizes a refused parameter in an OpenAI error object.
     *
     * Recognized form (documented by OpenAI, not captured): `code` is
     * `unsupported_parameter` (reason unsupported) or `unsupported_value`
     * (reason unsupported_value), and `param` names the parameter.
     *
     * @param array<string, mixed> $error The `error` object of the response.
     * @param int $statusCode The HTTP status code.
     * @param string $message The message of the exception.
     *
     * @return self|null The exception, or null when no refused parameter is recognized.
     */
    public static function fromOpenAIError(array $error, int $statusCode, string $message): ?self {
        $reasons = ['unsupported_parameter' => self::REASON_UNSUPPORTED, 'unsupported_value' => self::REASON_UNSUPPORTED_VALUE];
        $code = $error['code'] ?? null;
        $param = $error['param'] ?? null;

        if (!is_string($code) || !isset($reasons[$code]) || !is_string($param) || $param === '') {
            return null;
        }

        return new self($message, $statusCode, $code, 'openai', [self::OPENAI_NAMES[$param] ?? $param], $reasons[$code]);
    }

    /**
     * Returns the model the request was sent to.
     *
     * @return string|null The model, or null when it is not known.
     */
    public function getModel(): ?string {
        return $this->model;
    }

    /**
     * Returns the first refused parameter.
     *
     * @return string The parameter, as a ChatOption key.
     */
    public function getParameter(): string {
        return $this->parameters[0];
    }

    /**
     * Returns all refused parameters.
     *
     * A conflict names every parameter involved, in the order the provider named them.
     *
     * @return string[] The parameters, as ChatOption keys.
     */
    public function getParameters(): array {
        return $this->parameters;
    }

    /**
     * Returns the provider name.
     *
     * @return string The provider, for example 'anthropic'.
     */
    public function getProvider(): string {
        return $this->provider;
    }

    /**
     * Returns why the parameters were refused.
     *
     * @return string One of the REASON_* constants.
     */
    public function getReason(): string {
        return $this->reason;
    }

    /**
     * Returns a copy of this exception with the model set.
     *
     * The provider's error does not name the model, so the client adds the model of
     * the call. The copy's previous exception is this one.
     *
     * @param string $model The model the request was sent to.
     *
     * @return self The copy.
     */
    public function withModel(string $model): self {
        return new self($this->getMessage(), $this->getStatusCode(), $this->getProviderErrorCode(), $this->provider, $this->parameters, $this->reason, $model, $this);
    }
}
