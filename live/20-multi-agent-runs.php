<?php

/**
 * Live Test 20: Multi-agent runs (ADR-0064, epic #215)
 *
 * A Gemini (Vertex AI) parent delegates to an Anthropic sub-agent through
 * AgentTool, and
 * checks against the real APIs what the library reports:
 *
 *   - nested runs with their own usage, requests, tool calls and cost,
 *   - getTotalUsage() and getTotalCost() covering the parent and the agent,
 *   - status events tagged with the run, depth and agent,
 *   - limits on agent calls,
 *   - an agent's answer ending the request (finalAnswer),
 *   - the same reporting through streamChat().
 *
 * Whether a model calls a tool is up to the model. The prompts ask for it
 * explicitly; a run where the model did not call it fails with that reason.
 *
 * Usage:
 *   source keys/env.sh && php live/20-multi-agent-runs.php
 */

require_once __DIR__.'/helpers.php';

use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\PricingConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\AgentProfile;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\Tool;

section('Multi-agent runs');

/**
 * A billing agent on Anthropic that has to look up the invoices.
 */
function billingAgent(bool $finalAnswer = false): AgentTool {
    $client = anthropicClient();
    // Prices are only for the check; they do not need to match the real ones.
    $client->setPricing(new PricingConfig([
        $client->getConfig('model') => ['input' => 1.00, 'output' => 5.00],
    ]));

    $lookup = new Tool(
        'lookup_invoices',
        'Returns the invoices of the customer for a month. Always call it before answering.',
        // A required argument: Anthropic rejects a tool call whose input is an
        // empty list, which is how a call without arguments is sent today (#226).
        ['type' => 'object', 'properties' => ['month' => ['type' => 'string', 'description' => 'Month as YYYY-MM']], 'required' => ['month']],
        fn (array $args): string => json_encode(['month' => $args['month'] ?? null, 'invoices' => [
            ['id' => 'INV-7', 'amount_usd' => 20, 'date' => '2026-12-01'],
            ['id' => 'INV-7', 'amount_usd' => 20, 'date' => '2026-12-01'],
        ]])
    );

    return new AgentTool(
        name: 'billing',
        description: 'Billing specialist. Answers any question about charges, invoices and refunds.',
        provider: $client,
        profile: new AgentProfile(
            identity: 'You are a billing specialist.',
            instructions: ['Always call lookup_invoices first, with month 2026-12.', 'Answer in one short sentence.'],
            tools: [$lookup],
        ),
        finalAnswer: $finalAnswer,
    );
}

/**
 * A Gemini parent that records its status events.
 */
function supportClient(array &$events): WebFiori\Ai\Provider\Google\GoogleClient {
    $client = gemini2Client();
    $client->setPricing(new PricingConfig([
        $client->getConfig('model') => ['input' => 2.00, 'output' => 8.00],
    ]));
    $events = [];
    $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context) use (&$events): void
    {
        $events[] = [$status, $context];
    }));

    return $client;
}

function supportMessages(): array {
    return [
        new Message('system', 'You are a support assistant. For any billing question you must call the billing tool, then reply in one short sentence.'),
        new Message('user', 'Why was I charged twice this month?'),
    ];
}

function requireDelegation(?ChatResponse $response): void {
    if ($response === null) {
        throw new RuntimeException('The first request did not finish.');
    }

    if (count($response->getNestedRuns()) === 0) {
        throw new RuntimeException('The parent model did not call the billing agent.');
    }
}

function expect(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$options = [ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::MAX_TOOL_ITERATIONS => 4];

// ─── 1. Nested run, usage and cost ─────────────────────────────────────────────
$events = [];
$response = null;

run('Gemini parent → Anthropic agent: nested run is reported', function () use (&$events, &$response, $options)
{
    $response = supportClient($events)->chat(supportMessages(), [ChatOption::TOOLS => [billingAgent()]] + $options);
    requireDelegation($response);

    $run = $response->getNestedRuns()[0];
    echo "    → agent={$run->getAgent()} model={$run->getModel()} requests={$run->getRequestCount()} "
        ."tokens={$run->getUsage()?->getTotalTokens()} tools=".json_encode($run->getToolCalls())."\n";
    echo '    → answer: '.trim($response->getMessage()->getContent())."\n";

    expect($run->getAgent() === 'billing', 'agent name');
    expect(str_starts_with($run->getModel(), 'claude'), 'the agent ran on Anthropic');
    expect($run->getError() === null, 'the agent failed: '.$run->getError());
    expect($run->getRequestCount() >= 2, 'the agent should look up invoices, then answer');
    expect(in_array(['name' => 'lookup_invoices', 'ok' => true], $run->getToolCalls(), true), 'the agent did not call lookup_invoices');
    expect(($run->getUsage()?->getTotalTokens() ?? 0) > 0, 'the agent reported no usage');
});

run('getTotalUsage() = parent usage + agent usage', function () use (&$response)
{
    requireDelegation($response);
    $own = $response->getUsage();
    $agent = $response->getNestedRuns()[0]->getUsage();
    $total = $response->getTotalUsage();
    echo "    → own={$own->getTotalTokens()} agent={$agent->getTotalTokens()} total={$total->getTotalTokens()}\n";

    expect($total->getPromptTokens() === $own->getPromptTokens() + $agent->getPromptTokens(), 'prompt tokens do not add up');
    expect($total->getCompletionTokens() === $own->getCompletionTokens() + $agent->getCompletionTokens(), 'completion tokens do not add up');
});

run('getTotalCost() = parent cost + agent cost, each at its own prices', function () use (&$response)
{
    requireDelegation($response);
    $own = $response->getCost();
    $agent = $response->getNestedRuns()[0]->getCost();
    $total = $response->getTotalCost();
    expect($own !== null && $agent !== null && $total !== null, 'a cost is missing');
    printf("    → own=%.6f agent=%.6f total=%.6f %s\n", $own->getTotal(), $agent->getTotal(), $total->getTotal(), $total->getCurrency());

    $usage = $response->getNestedRuns()[0]->getUsage();
    $expectedAgent = $usage->getPromptTokens() / 1e6 * 1.00 + $usage->getCompletionTokens() / 1e6 * 5.00;
    expect(abs($agent->getTotal() - $expectedAgent) < 1e-9, 'the agent was not priced at its own rates');
    expect(abs($total->getTotal() - $own->getTotal() - $agent->getTotal()) < 1e-9, 'costs do not add up');
});

// ─── 2. Events ─────────────────────────────────────────────────────────────────
run('status events are tagged with their run', function () use (&$events, &$response)
{
    requireDelegation($response);
    $nested = array_filter($events, fn ($e) => ($e[1]['depth'] ?? null) === 1);
    $completed = array_values(array_filter($events, fn ($e) => $e[0] === Status::COMPLETED));
    $statuses = array_column($events, 0);
    echo '    → '.count($events).' events, '.count($nested)." from the agent\n";

    expect(count(array_filter($events, fn ($e) => !isset($e[1]['run_id']))) === 0, 'an event has no run_id');
    expect(count($nested) > 0, 'no event from the agent reached the parent emitter');
    expect(count(array_filter($nested, fn ($e) => ($e[1]['agent'] ?? null) !== 'billing')) === 0, 'an agent event is not tagged with the agent');
    expect(in_array(Status::AGENT_STARTED, $statuses, true) && in_array(Status::AGENT_COMPLETED, $statuses, true), 'agent lifecycle events missing');
    expect(!isset(end($completed)[1]['depth']), 'the last completed event should be the request');
});

// ─── 3. Limits ─────────────────────────────────────────────────────────────────
run('MAX_AGENT_CALLS = 0: the agent does not run and the request still answers', function () use ($options)
{
    $events = [];
    $response = supportClient($events)->chat(supportMessages(), [ChatOption::TOOLS => [billingAgent()], ChatOption::MAX_AGENT_CALLS => 0] + $options);
    $limit = array_values(array_filter($events, fn ($e) => $e[0] === Status::AGENT_LIMIT_REACHED));
    echo '    → answer: '.trim($response->getMessage()->getContent())."\n";

    expect(count($response->getNestedRuns()) === 0, 'an agent ran despite the limit');
    expect(count($limit) > 0, 'AGENT_LIMIT_REACHED was not emitted (did the model call the tool?)');
    expect($limit[0][1]['limit'] === 'calls' && $limit[0][1]['max'] === 0, 'wrong limit details');
    expect(trim($response->getMessage()->getContent()) !== '', 'the request did not answer');
});

// ─── 4. Final answer ───────────────────────────────────────────────────────────
run('finalAnswer: the agent\'s answer ends the request without another parent turn', function () use ($options)
{
    $events = [];
    $run = RunContext::root();
    $response = supportClient($events)->chat(supportMessages(), [ChatOption::TOOLS => [billingAgent(true)], ChatOption::RUN_CONTEXT => $run] + $options);
    requireDelegation($response);
    echo "    → parent requests={$run->getTrace()->getRequestCount()} finish={$response->getFinishReason()}\n";
    echo '    → answer: '.trim($response->getMessage()->getContent())."\n";

    expect($response->getFinishReason() === ChatResponse::FINISH_TOOL_FINAL, 'finish reason is not tool_final');
    expect($run->getTrace()->getRequestCount() === 1, 'the parent sent more than one request');
    expect(trim($response->getMessage()->getContent()) !== '', 'empty answer');
});

// ─── 5. Streaming ──────────────────────────────────────────────────────────────
run('streamChat(): nested run and total usage on completion', function () use ($options)
{
    $events = [];
    $streamed = '';
    $completed = null;
    supportClient($events)->streamChat(
        supportMessages(),
        function (string $token) use (&$streamed): void
        {
            $streamed .= $token;
        },
        function ($response) use (&$completed): void
        {
            $completed = $response;
        },
        null,
        [ChatOption::TOOLS => [billingAgent()]] + $options
    );
    expect($completed instanceof ChatResponse, 'no completion');
    requireDelegation($completed);
    echo '    → streamed: '.trim($streamed)."\n";

    expect(trim($streamed) !== '', 'nothing was streamed');
    expect($completed->getTotalUsage()->getTotalTokens() > $completed->getUsage()->getTotalTokens(), 'the total does not include the agent');
    expect(count(array_filter($events, fn ($e) => ($e[1]['agent'] ?? null) === 'billing')) > 0, 'no tagged agent event');
});
