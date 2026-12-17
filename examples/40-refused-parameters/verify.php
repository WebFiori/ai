<?php

/**
 * Example 40: Parameters a Model Refuses — Verification
 *
 * Run: php examples/40-refused-parameters/verify.php
 *
 * Some models refuse request options that others accept (Claude Sonnet 5.5
 * rejects temperature, Claude Haiku 4.5 rejects temperature together with top_p,
 * Gemini rejects out-of-range values). Uses FakeHttpClient with error bodies
 * captured from the real APIs (no API key, no network). Shows (ADR-0065):
 *   1. UnsupportedParameterException: what was refused and why
 *   2. dropOptions: never send an option to a model that refuses it
 *   3. RETRY_WITHOUT_REFUSED_HINTS: retry once without a refused hint
 *   4. Streaming: an HTTP error is reported instead of an empty answer
 */
require_once __DIR__.'/../../vendor/autoload.php';

use WebFiori\Ai\ChatOption;
use WebFiori\Ai\Exception\ProviderException;
use WebFiori\Ai\Exception\StreamingException;
use WebFiori\Ai\Exception\UnsupportedParameterException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\ModelAliases;
use WebFiori\Ai\Provider\Anthropic\AnthropicClient;
use WebFiori\Ai\Provider\Anthropic\AnthropicClientConfig;
use WebFiori\Ai\Provider\Google\GoogleClient;
use WebFiori\Ai\Provider\Google\GoogleClientConfig;

echo "=== Parameters a Model Refuses Verification ===\n\n";

$failures = 0;

function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '  ✅ ' : '  ❌ ').$label."\n";

    if (!$ok) {
        $failures++;
    }
}

/** An Anthropic error body, as the API returns it. */
function refusal(string $message): HttpResponse {
    return new HttpResponse(400, [], json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => $message]]));
}

function answer(string $text): HttpResponse {
    return new HttpResponse(200, [], json_encode(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]));
}

function claude(array $responses, array $dropOptions = []): array {
    $http = new FakeHttpClient();

    foreach ($responses as $response) {
        $http->addResponse($response);
    }
    $client = new AnthropicClient(new AnthropicClientConfig(apiKey: 'test-key', model: 'claude-haiku-4-5', dropOptions: $dropOptions));
    $client->setHttpClient($http);

    return [$client, $http];
}

function body(FakeHttpClient $http, int $i): array {
    return json_decode($http->getRequests()[$i]->getBody(), true);
}

$hi = [new Message('user', 'Hello')];

// ─── 1. What was refused ─────────────────────────────────────────────────────
echo "1. UnsupportedParameterException\n";
[$client] = claude([refusal('`temperature` is deprecated for this model.')]);

try {
    $client->chat($hi, ['model' => 'claude-sonnet-5-5', 'temperature' => 0.2]);
    check('the call fails', false);
} catch (UnsupportedParameterException $e) {
    check('names the parameter as a ChatOption key: temperature', $e->getParameters() === ['temperature']);
    check('reason: unsupported', $e->getReason() === UnsupportedParameterException::REASON_UNSUPPORTED);
    check('names the model of the call: claude-sonnet-5-5', $e->getModel() === 'claude-sonnet-5-5');
    check('is still a ProviderException (status 400)', $e instanceof ProviderException && $e->getStatusCode() === 400);
}

[$client] = claude([refusal('`temperature` and `top_p` cannot both be specified for this model. Please use only one.')]);

try {
    $client->chat($hi, ['temperature' => 0.2, 'top_p' => 0.9]);
} catch (UnsupportedParameterException $e) {
    check('a conflict names both: temperature, top_p', $e->getParameters() === ['temperature', 'top_p'] && $e->getReason() === 'conflict');
}

$http = new FakeHttpClient();
$http->addResponse(new HttpResponse(400, [], json_encode(['error' => ['code' => 400, 'message' => 'Unable to submit request because it has a temperature value of 5 but the supported range is from 0 (inclusive) to 2.0001 (exclusive).', 'status' => 'INVALID_ARGUMENT']])));
$gemini = new GoogleClient(new GoogleClientConfig(model: 'gemini-2.5-flash', apiKey: 'test-key'));
$gemini->setHttpClient($http);

try {
    $gemini->chat($hi, ['temperature' => 5.0]);
} catch (UnsupportedParameterException $e) {
    check('Gemini range error: temperature, out_of_range', $e->getParameters() === ['temperature'] && $e->getReason() === 'out_of_range');
}

[$client] = claude([refusal('max_tokens: Field required')]);

try {
    $client->chat($hi);
} catch (ProviderException $e) {
    check('an error that names no refused parameter stays a plain ProviderException', get_class($e) === ProviderException::class);
}

// ─── 2. dropOptions ──────────────────────────────────────────────────────────
echo "\n2. dropOptions in the client config\n";
[$client, $http] = claude([answer('a'), answer('b'), answer('c')], ['claude-sonnet-5-5' => [ChatOption::TEMPERATURE, ChatOption::TOP_P]]);
$client->setModelAliases(new ModelAliases(['strong' => 'claude-sonnet-5-5']));

$client->chat($hi, ['temperature' => 0.2, 'top_p' => 0.9]);
$client->chat($hi, ['temperature' => 0.2, 'top_p' => 0.9, 'model' => 'claude-sonnet-5-5']);
$client->chat($hi, ['temperature' => 0.2, 'model' => 'strong']);

check('the default model (haiku) still gets temperature', (body($http, 0)['temperature'] ?? null) === 0.2);
check('a call that switches to sonnet-5-5 does not send temperature or top_p', !isset(body($http, 1)['temperature']) && !isset(body($http, 1)['top_p']));
check('the map is matched after model aliases ("strong" → sonnet-5-5)', !isset(body($http, 2)['temperature']));

// ─── 3. Retry without the refused hint ───────────────────────────────────────
echo "\n3. RETRY_WITHOUT_REFUSED_HINTS\n";
[$client, $http] = claude([refusal('`temperature` is deprecated for this model.'), answer('the answer')]);
$warnings = [];
$client->setLogCallback(function (string $level, string $message, array $context) use (&$warnings): void
{
    if ($level === 'warning') {
        $warnings[] = $context;
    }
});

$response = $client->chat($hi, ['model' => 'claude-sonnet-5-5', 'temperature' => 0.2, 'max_tokens' => 50, ChatOption::RETRY_WITHOUT_REFUSED_HINTS => true]);

check('the call answers', $response->getMessage()->getContent() === 'the answer');
check('two requests: the refused one and the retry', count($http->getRequests()) === 2);
check('the retry has no temperature but keeps max_tokens', !isset(body($http, 1)['temperature']) && body($http, 1)['max_tokens'] === 50);
check('a warning names model, option, reason and value', ($warnings[0] ?? []) === ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'option' => 'temperature', 'reason' => 'unsupported', 'value' => 0.2]);

[$client, $http] = claude([refusal('`temperature` and `top_p` cannot both be specified for this model. Please use only one.'), answer('ok')]);
$client->chat($hi, ['temperature' => 0.2, 'top_p' => 0.9, ChatOption::RETRY_WITHOUT_REFUSED_HINTS => true]);
check('a conflict drops only top_p; temperature survives', body($http, 1)['temperature'] === 0.2 && !isset(body($http, 1)['top_p']));

[$client, $http] = claude([refusal('stop_sequences: Extra inputs are not permitted'), answer('ok')]);

try {
    $client->chat($hi, [ChatOption::STOP => ['x'], ChatOption::RETRY_WITHOUT_REFUSED_HINTS => true]);
} catch (UnsupportedParameterException $e) {
    check('stop (an option that is not a sampling hint) is never dropped', $e->getParameters() === ['stop'] && count($http->getRequests()) === 1);
}

// ─── 4. Streaming ────────────────────────────────────────────────────────────
echo "\n4. Streaming\n";
$http = new FakeHttpClient();
$http->addStreamingErrorResponse(refusal('`temperature` is deprecated for this model.'));
$client = new AnthropicClient(new AnthropicClientConfig(apiKey: 'test-key', model: 'claude-sonnet-5-5'));
$client->setHttpClient($http);
$completed = false;
$error = null;

$client->streamChat($hi, function (): void
{
}, function () use (&$completed): void
{
    $completed = true;
}, function ($e) use (&$error): void
{
    $error = $e;
}, ['temperature' => 0.2]);

check('an HTTP error is reported to onError, not as an empty answer', !$completed && $error instanceof StreamingException);
check('its previous exception is the UnsupportedParameterException', $error?->getPrevious() instanceof UnsupportedParameterException);

$http = new FakeHttpClient();
$http->addStreamingErrorResponse(refusal('`temperature` is deprecated for this model.'));
$http->addStreamingChunks([
    "event: content_block_delta\ndata: ".json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'streamed']])."\n\n",
    "event: message_delta\ndata: ".json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]])."\n\n",
]);
$client->setHttpClient($http);
$text = '';
$client->streamChat($hi, function (string $t) use (&$text): void
{
    $text .= $t;
}, null, null, ['temperature' => 0.2, ChatOption::RETRY_WITHOUT_REFUSED_HINTS => true]);
check('the retry works when streaming too', $text === 'streamed' && count($http->getRequests()) === 2);

echo "\n".($failures === 0 ? "All checks passed.\n" : "{$failures} check(s) failed.\n");
exit($failures === 0 ? 0 : 1);
