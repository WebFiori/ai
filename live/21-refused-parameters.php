<?php

/**
 * Live Test 21: Parameters a model refuses (ADR-0065, #209, #210, #211, #231)
 *
 * Sends options that real models refuse and checks what the library reports:
 *
 *   - UnsupportedParameterException with the parameter, reason and model,
 *     for Anthropic (unsupported, conflict) and Gemini (out_of_range);
 *   - the same exception from streamChat(), instead of an empty answer (#231);
 *   - dropOptions keeping a refused option out of the request;
 *   - RETRY_WITHOUT_REFUSED_HINTS answering after one retry, with a warning.
 *
 * The refused requests are rejected before any generation, so they cost nothing.
 *
 * Usage:
 *   source keys/env.sh && php live/21-refused-parameters.php
 */

require_once __DIR__.'/helpers.php';

use WebFiori\Ai\ChatOption;
use WebFiori\Ai\Exception\StreamingException;
use WebFiori\Ai\Exception\UnsupportedParameterException;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\Anthropic\AnthropicClient;
use WebFiori\Ai\Provider\Anthropic\AnthropicClientConfig;

section('Parameters a model refuses');

// A model that refuses temperature, top_p and top_k.
const STRICT_CLAUDE = 'claude-sonnet-5-5';

function expectRefusal(callable $call, array $parameters, string $reason, string $model): void {
    try {
        $call();
    } catch (UnsupportedParameterException $e) {
        echo '    → '.json_encode($e->getParameters())." {$e->getReason()} {$e->getProvider()} {$e->getModel()}\n";

        if ($e->getParameters() !== $parameters || $e->getReason() !== $reason || $e->getModel() !== $model) {
            throw new RuntimeException('unexpected refusal details');
        }

        return;
    }

    throw new RuntimeException('the request was not refused');
}

function hello(): array {
    return [new Message('user', 'Reply with the single word: ok')];
}

run('Anthropic: a refused option is an UnsupportedParameterException', function ()
{
    expectRefusal(fn () => anthropicClient()->chat(hello(), ['model' => STRICT_CLAUDE, 'temperature' => 0.5, 'max_tokens' => 5]), ['temperature'], 'unsupported', STRICT_CLAUDE);
});

run('Anthropic: a conflict names both options', function ()
{
    $client = anthropicClient();
    expectRefusal(fn () => $client->chat(hello(), ['temperature' => 0.5, 'top_p' => 0.9, 'max_tokens' => 5]), ['temperature', 'top_p'], 'conflict', $client->getConfig('model'));
});

run('Gemini: an out-of-range value is an UnsupportedParameterException', function ()
{
    expectRefusal(fn () => gemini2Client()->chat(hello(), ['temperature' => 5.0, 'max_tokens' => 5]), ['temperature'], 'out_of_range', GEMINI_2_MODEL);
});

run('streamChat(): the refusal reaches onError instead of an empty answer', function ()
{
    $completed = false;
    $error = null;
    anthropicClient()->streamChat(hello(), function (): void
    {
    }, function () use (&$completed): void
    {
        $completed = true;
    }, function ($e) use (&$error): void
    {
        $error = $e;
    }, ['model' => STRICT_CLAUDE, 'temperature' => 0.5, 'max_tokens' => 5]);

    if ($completed || !$error instanceof StreamingException || !$error->getPrevious() instanceof UnsupportedParameterException) {
        throw new RuntimeException('the streaming refusal was not reported');
    }
    echo '    → onError: '.$error->getMessage()."\n";
});

run('dropOptions: the refused options are not sent to that model', function ()
{
    $client = new AnthropicClient(new AnthropicClientConfig(
        apiKey: getenv('ANTHROPIC_API_KEY'),
        model: getenv('ANTHROPIC_MODEL') ?: 'claude-haiku-4-5-20251001',
        dropOptions: [STRICT_CLAUDE => [ChatOption::TEMPERATURE, ChatOption::TOP_P, 'top_k']],
    ));
    $strict = $client->chat(hello(), ['model' => STRICT_CLAUDE, 'temperature' => 0.5, 'top_p' => 0.9, 'max_tokens' => 5]);
    $default = $client->chat(hello(), ['temperature' => 0.5, 'max_tokens' => 5]);
    echo '    → '.STRICT_CLAUDE.': '.trim($strict->getMessage()->getContent()).' / default model with temperature: '.trim($default->getMessage()->getContent())."\n";

    return trim($strict->getMessage()->getContent()) !== '' && trim($default->getMessage()->getContent()) !== '';
});

run('RETRY_WITHOUT_REFUSED_HINTS: chat() and streamChat() answer after one retry', function ()
{
    $warnings = [];
    $client = anthropicClient();
    $client->setLogCallback(function (string $level, string $message, array $context) use (&$warnings): void
    {
        if ($level === 'warning') {
            $warnings[] = $context;
        }
    });
    $options = ['model' => STRICT_CLAUDE, 'temperature' => 0.5, 'max_tokens' => 5, ChatOption::RETRY_WITHOUT_REFUSED_HINTS => true];

    $answer = trim($client->chat(hello(), $options)->getMessage()->getContent());
    $streamed = '';
    $client->streamChat(hello(), function (string $t) use (&$streamed): void
    {
        $streamed .= $t;
    }, null, null, $options);
    echo "    → chat: {$answer} / stream: ".trim($streamed).' / warnings: '.count($warnings)."\n";

    return $answer !== '' && trim($streamed) !== '' && count($warnings) === 2 && $warnings[0]['option'] === 'temperature';
});
