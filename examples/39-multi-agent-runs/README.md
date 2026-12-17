# Example 39: Multi-Agent Runs

A support assistant delegates to a billing agent through `AgentTool`. The library reports what the request really cost, tags the status events of each agent, can limit how many agents run, and can end the request with the agent's answer. See ADR-0064 and the [Multi-Agent Runs](https://github.com/WebFiori/docs/blob/main/ai-multi-agent.md) docs.

## Run

```bash
php examples/39-multi-agent-runs/verify.php
```

It uses `FakeHttpClient`, so it needs no API key and no network. To run the same scenarios against real providers, see `live/20-multi-agent-runs.php`.

## What a request cost

```php
$response = $client->chat($messages, [
    ChatOption::TOOLS => [$billing],
    ChatOption::AUTO_EXECUTE_TOOLS => true,
]);

$response->getUsage();       // the parent's own requests
$response->getTotalUsage();  // the parent plus every agent run
$response->getTotalCost();   // the same for cost

foreach ($response->getNestedRuns() as $run) {
    $run->getAgent();         // 'billing'
    $run->getModel();         // the model the agent used
    $run->getRequestCount();  // requests the agent sent
    $run->getToolCalls();     // [['name' => 'lookup_invoice', 'ok' => true]]
    $run->getCost();          // priced with the agent's own PricingConfig
    $run->getError();         // set when the agent failed
}
```

`getTotalCost()` is `null` when the agents are priced in different currencies.

## Status events

Every event has a `run_id`. Events of an agent also have `depth`, `agent` and `parent_tool_call_id`, so the agent's `completed` event can be told apart from the final one:

```php
if ($status === Status::COMPLETED && !isset($context['depth'])) {
    // the whole request is done
}
```

`AGENT_STARTED`, `AGENT_COMPLETED`, `AGENT_FAILED` and `AGENT_LIMIT_REACHED` report each agent call.

## Limits

```php
ChatOption::MAX_AGENT_DEPTH => 1,   // agents may not call agents
ChatOption::MAX_AGENT_CALLS => 2,   // at most 2 agent runs per request
new AgentTool(/* ... */, maxCallsPerRun: 1);
```

A refused agent does not run. The model gets an error result saying which limit was reached. A nested `chat()` deeper than the limit throws `RunLimitException`.

## Ending with the agent's answer

```php
new AgentTool(/* ... */, finalAnswer: true);
// or, from any tool:
return ToolResponse::final($text);
```

When every tool of an iteration returns a final result, the request ends with that text (`ChatResponse::FINISH_TOOL_FINAL`) and the parent model is not asked to rewrite it.

## Tools per request and run hooks

```php
$billing->setToolsResolver(fn (array $arguments, RunContext $run): array => $isAdmin ? [$lookup, $refund] : [$lookup]);
$billing->setRunHooks($before, $after);   // $after always runs
```

## Your own tool that calls `chat()`

Implement `RunAwareToolInterface` and pass `ChatOption::RUN_CONTEXT => $run->child()` to the nested call, so it is tagged and counted toward the depth limit.
