# Example 41: Suspend and Resume the Tool Loop

A tool can ask the user a question in the middle of a tool loop. The run pauses, the application stores its state, and a later request resumes it with the answer. The tool results gathered so far are kept, so no work is repeated. See ADR-0066.

## Run

```bash
php examples/41-suspend-resume/verify.php
```

It uses `FakeHttpClient`, so it needs no API key and no network. To run the same flow against real providers, see `live/22-suspend-resume.php`.

## Asking a question

```php
$chooseTeam = new Tool('choose_team', 'Ask the user which team should handle the request', $parameters,
    fn (): ToolResponse => ToolResponse::needsInput('Which team should handle this?', ['billing', 'technical']));

$response = $client->chat($messages, [ChatOption::TOOLS => [$chooseTeam], ChatOption::AUTO_EXECUTE_TOOLS => true]);

if ($response->isPaused()) {
    $question = $response->getPausedRun()->getPendingInputs()[0];
    $_SESSION['paused_run'] = $response->getPausedRun()->toArray();
    // Show $question->getQuestion() and $question->getOptions() to the user.
}
```

On the next request:

```php
$state = PausedRun::fromArray($_SESSION['paused_run']);
$response = $client->resume($state, $answer, $options);
```

`chat([], $options + [ChatOption::RESUME => $state, ChatOption::RESUME_ANSWER => $answer])` is the same call. It works through `FallbackProvider`, `ModelRouter` and anything else that passes options on. The resuming call needs `AUTO_EXECUTE_TOOLS` and the tools of the paused run.

A tool without `InputAwareToolInterface` gets the answer as its result: `The user answered: billing`.

## Confirming before acting

A tool with a side effect asks first and acts only when the user confirms. It implements `InputAwareToolInterface`, whose `executeWithAnswer()` receives the arguments of the call that asked:

```php
public function execute(array $arguments): string|ToolResponse {
    return ToolResponse::needsInput("Delete all records older than {$arguments['before']}?", ['yes', 'no']);
}

public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
    return match ($answer) {
        'yes' => $this->delete($arguments['before']),
        'no' => 'The user cancelled. Nothing was deleted.',
        default => ToolResponse::needsInput('Please answer yes or no.', ['yes', 'no']),
    };
}
```

Returning `needsInput()` again pauses the run again, without a request to the model.

## Several questions

The other tools of the iteration run before the pause, so several tools can ask at once. Answer them with a map from tool call id to answer:

```php
$client->resume($state, ['call_2' => 'billing', 'call_3' => 'high'], $options);
```

A string answer is only accepted when exactly one question is pending.

## Storing the state

The state goes back to the model as is, so a changed state could inject messages or fake tool results. Store it where only your application can change it, or sign it:

```php
$stored = $response->getPausedRun()->toArray($key);   // adds an HMAC-SHA256 signature
$client->chat([], $options + [
    ChatOption::RESUME => $stored,
    ChatOption::RESUME_ANSWER => $answer,
    ChatOption::RESUME_SIGNING_KEY => $key,           // or [$newKey, $oldKey] while rotating
    ChatOption::RESUME_MAX_AGE => 3600,               // seconds
]);
```

- The key has at least 32 bytes. The library never reads it from the environment and never logs it.
- A changed state fails with `ResumeStateException` (`bad_signature`), and one without a signature fails with `missing_signature`.
- An older state fails with `expired`.
- Every check runs before a request is sent.

Signing does not hide the content, does not stop a second resume of the same state (record `getRunId()`), and does not bind the state to a user (keep it in the user's session).

## Streaming

`streamChat()` pauses the same way: `onComplete` receives the paused response, and no tokens of that turn are streamed. Pass `RESUME` and `RESUME_ANSWER` to `streamChat()` to stream the rest.

## Nested agents

Only the top-level run pauses for now. A tool inside an `AgentTool`'s sub-agent that asks gets an error result (error type `Status::TOOL_ERROR_INPUT_NOT_SUPPORTED`), and the sub-agent's model can ask in its answer. Pausing inside agents is tracked in #234.
