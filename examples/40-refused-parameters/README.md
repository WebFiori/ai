# Example 40: Parameters a Model Refuses

Models of one provider accept different options. Claude Sonnet 5.5 rejects `temperature`, `top_p` and `top_k`. Claude Haiku 4.5 rejects `temperature` together with `top_p`. Gemini rejects values outside their range. This example shows the three tools the library has for this, and how streaming reports the error. See ADR-0065.

## Run

```bash
php examples/40-refused-parameters/verify.php
```

It uses `FakeHttpClient` with error bodies captured from the real APIs, so it needs no API key and no network. To run the same cases against the real providers, see `live/21-refused-parameters.php`.

## Knowing what was refused

```php
try {
    $client->chat($messages, ['model' => 'claude-sonnet-5-5', 'temperature' => 0.2]);
} catch (UnsupportedParameterException $e) {
    $e->getParameters(); // ['temperature']
    $e->getReason();     // 'unsupported', 'unsupported_value', 'out_of_range' or 'conflict'
    $e->getModel();      // 'claude-sonnet-5-5'
}
```

It is a `ProviderException`, so existing handlers keep working. An error that names no refused parameter stays a plain `ProviderException`.

## Not sending an option to a model that refuses it

```php
new AnthropicClientConfig(apiKey: $key, model: 'claude-haiku-4-5', dropOptions: [
    'claude-sonnet-5-5' => [ChatOption::TEMPERATURE, ChatOption::TOP_P],
]);
```

A list applies to every model of the client. A map applies to the named model only, matched against the model the call uses, after `ChatOption::MODEL` and model aliases.

## Retrying without the refused hint

```php
$client->chat($messages, ['temperature' => 0.2, ChatOption::RETRY_WITHOUT_REFUSED_HINTS => true]);
```

- Only sampling hints are dropped: `temperature`, `top_p`, `top_k`, `frequency_penalty` and `presence_penalty`.
- For a conflict, only the last-named hint is dropped.
- There is at most one retry per call, and it logs a warning so you can add the option to `dropOptions`.

## Streaming

An HTTP error response to `streamChat()` now reaches `onError` as a `StreamingException`, whose previous exception is the mapped error. Without `onError`, the error is thrown. The retry works for streaming too.
