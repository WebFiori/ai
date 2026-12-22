# Example 42: A Time Budget for a Run

A run that calls agents can take a long time, and each nested run can use the provider timeout for every request it makes. A host with a request limit of its own, such as a web server's execution timeout, needs the run to end with an answer before that limit cuts the response off. `ChatOption::RUN_TIME_LIMIT` gives a run a soft time budget in seconds. See ADR-0067.

## Run

```bash
php examples/42-run-time-budget/verify.php
```

It uses `FakeHttpClient` and short sleeps, so it needs no API key and no network. To run the same flow against real providers, see `live/23-run-time-budget.php`.

## The soft stop

```php
$response = $client->chat($messages, [
    ChatOption::TOOLS => $tools,
    ChatOption::AUTO_EXECUTE_TOOLS => true,
    ChatOption::RUN_TIME_LIMIT => 25,   // seconds, set on the top-level call
]);
```

The budget is checked before each tool call and each request. Nothing in flight is interrupted. When it is spent:

- A tool call that was not started is skipped. Its result tells the model that the time limit was reached.
- The top-level run asks the model **once more, without tools**, so it answers from what it has. That request can end after the budget, so set the budget under your host's limit.
- If that request fails, the response is the text the model had so far, which can be empty.
- The finish reason is `ChatResponse::FINISH_TIME_LIMIT`, the usage covers every request, and `Status::TIME_LIMIT_REACHED` is emitted once with `limit_seconds`, `used_seconds` and `scope`.
- A cancelled run never makes a final request.

Without `RUN_TIME_LIMIT`, nothing changes.

## The time left

`RunContext::getRemainingSeconds()` returns the seconds left, never below 0, or `null` without a budget. A tool that implements `RunAwareToolInterface` can use it to choose a request timeout that fits. The library does not change any timeout with it.

## Agents

Nested runs share the budget. Only the top-level run asks the model once more, so the run ends at most one request after the budget, whatever the depth.

- An agent call that finds the budget spent is not started. It reports `AGENT_LIMIT_REACHED` with limit `time`, like the other limits.
- An agent that is cut short returns the text it had, with a note, and never as a final answer. Its `RunResult::isTimeLimited()` is true, and so is `time_limited` in its `AGENT_COMPLETED` event.

## A pause

With suspend and resume (example 41) a run can span several calls. `RUN_TIME_SCOPE` says what the budget covers:

```php
ChatOption::RUN_TIME_SCOPE => RunTimeScope::CALL,   // default: each call has its own budget
ChatOption::RUN_TIME_SCOPE => RunTimeScope::RUN,    // one budget for the working time of the whole run
```

`CALL` fits a host limit, which is also per request: the time the user spends answering never counts. `RUN` continues with the budget minus the time the run worked before it paused (`PausedRun::getTimeUsed()`, signed with the rest of the state). When nothing is left, the calls that got an answer still run, since they are the user's decision, and then the model gets its final request.

## The hard stop

The budget is soft. To abort a request that is already running, or to stop at a moment the run must not pass, give the run a cancellation token with a deadline:

```php
$deadline = microtime(true) + 28;
$source = new CancellationTokenSource(fn (): bool => microtime(true) > $deadline, 0);

$client->chat($messages, [ChatOption::CANCELLATION_TOKEN => $source->getToken(), /* ... */]);
```

It reaches nested runs and ends the run with `OperationCancelledException` and no answer. Use both: the soft budget a little under the hard limit, so a run normally ends with an answer.

## Streaming

`streamChat()` follows the same rules. The final request streams its tokens, and `onComplete` receives the response with finish reason `time_limit`. If the final request fails, the text so far is streamed as one chunk and the failure is logged, not sent to `onError`.
