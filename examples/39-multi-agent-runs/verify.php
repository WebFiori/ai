<?php

/**
 * Example 39: Multi-Agent Runs Verification
 *
 * Run: php examples/39-multi-agent-runs/verify.php
 *
 * A support assistant delegates to a billing agent through AgentTool, using
 * FakeHttpClient (no API key, no network). It shows (ADR-0064, epic #215):
 *   1. What the request really cost: nested runs, total usage and total cost
 *   2. Status events tagged with the run they belong to
 *   3. Limits on agent calls
 *   4. Ending the request with the agent's answer
 *   5. Choosing the agent's tools per request, and hooks around its runs
 *   6. A tool of your own that starts a nested chat() with RunContext
 */
require_once __DIR__.'/../../vendor/autoload.php';

use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Exception\RunLimitException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\PricingConfig;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunResult;
use WebFiori\Ai\Run\RunStats;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\AgentProfile;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\RunAwareToolInterface;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolResponse;

echo "=== Multi-Agent Runs Verification ===\n\n";

$failures = 0;

function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '  ✅ ' : '  ❌ ').$label."\n";

    if (!$ok) {
        $failures++;
    }
}

/** A chat completion that asks for tools. Each call is [id, tool name]. */
function toolCalls(array $calls, int $prompt, int $completion, string $model = 'gpt-4o'): HttpResponse {
    $toolCalls = [];

    foreach ($calls as [$id, $name]) {
        $toolCalls[] = ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{"task":"Why was I charged twice?"}']];
    }

    return new HttpResponse(200, [], json_encode([
        'model' => $model,
        'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls], 'finish_reason' => 'tool_calls']],
        'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion],
    ]));
}

function text(string $text, int $prompt, int $completion, string $model = 'gpt-4o'): HttpResponse {
    return new HttpResponse(200, [], json_encode([
        'model' => $model,
        'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => $prompt, 'completion_tokens' => $completion],
    ]));
}

function client(string $model, array $responses, ?array &$events = null): OpenAIClient {
    $http = new FakeHttpClient();

    foreach ($responses as $response) {
        $http->addResponse($response);
    }
    $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'test-key', model: $model));
    $client->setHttpClient($http);
    $events = [];
    $client->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context) use (&$events): void
    {
        $events[] = [$status, $context];
    }));

    return $client;
}

$invoiceLookup = new Tool(
    'lookup_invoice',
    'Looks up the invoices of the customer.',
    ['type' => 'object', 'properties' => new stdClass()],
    fn (): string => json_encode(['invoices' => [['id' => 'INV-7', 'amount' => 20], ['id' => 'INV-7', 'amount' => 20]]])
);
$tools = [ChatOption::AUTO_EXECUTE_TOOLS => true];
$question = [new Message('user', 'Why was I charged twice?')];

// ─── 1. What the request really cost ─────────────────────────────────────────
echo "1. Nested runs, total usage and total cost\n";
$billingClient = client('gpt-4o-mini', [
    toolCalls([['b1', 'lookup_invoice']], 300, 20, 'gpt-4o-mini'),
    text('Invoice INV-7 was charged twice. A refund is on the way.', 400, 30, 'gpt-4o-mini'),
]);
$billingClient->setPricing(new PricingConfig(['gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60]]));
$billing = new AgentTool(
    name: 'billing',
    description: 'Answers questions about invoices and refunds.',
    provider: $billingClient,
    profile: new AgentProfile(identity: 'You are a billing specialist.', tools: [$invoiceLookup]),
);
$parent = client('gpt-4o', [toolCalls([['p1', 'billing']], 1000, 50), text('You were charged twice for INV-7; a refund is on the way.', 1200, 40)], $events);
$parent->setPricing(new PricingConfig(['gpt-4o' => ['input' => 2.50, 'output' => 10.00]]));

$response = $parent->chat($question, [ChatOption::TOOLS => [$billing]] + $tools);
$runs = $response->getNestedRuns();

check('one nested run, by the billing agent', count($runs) === 1 && $runs[0]->getAgent() === 'billing');
check('the agent ran on its own model (gpt-4o-mini)', $runs[0]->getModel() === 'gpt-4o-mini');
check('the agent sent 2 requests and called lookup_invoice', $runs[0]->getRequestCount() === 2 && $runs[0]->getToolCalls() === [['name' => 'lookup_invoice', 'ok' => true]]);
check('getUsage() is the parent\'s own 2200 + 90 tokens', $response->getUsage()->getPromptTokens() === 2200 && $response->getUsage()->getCompletionTokens() === 90);
check('getTotalUsage() adds the agent: 2900 + 140 tokens', $response->getTotalUsage()->getPromptTokens() === 2900 && $response->getTotalUsage()->getCompletionTokens() === 140);
$agentCost = 700 / 1e6 * 0.15 + 50 / 1e6 * 0.60;
check('the agent is priced at its own rates', abs($runs[0]->getCost()->getTotal() - $agentCost) < 1e-12);
check('getTotalCost() = parent cost + agent cost', abs($response->getTotalCost()->getTotal() - ($response->getCost()->getTotal() + $agentCost)) < 1e-12);
$restored = ChatResponse::fromArray(json_decode(json_encode($response->toArray()), true));
check('nested runs survive toArray() / fromArray()', $restored->getNestedRuns() == $runs);

// ─── 2. Status events ────────────────────────────────────────────────────────
echo "\n2. Status events tagged with their run\n";
$completed = array_values(array_filter($events, fn ($e) => $e[0] === Status::COMPLETED));
check('every event has a run_id', count(array_filter($events, fn ($e) => isset($e[1]['run_id']))) === count($events));
check('the agent\'s completed event has depth 1 and agent "billing"', ($completed[0][1]['depth'] ?? null) === 1 && ($completed[0][1]['agent'] ?? null) === 'billing');
check('the last completed event is the request (no depth)', !isset($completed[1][1]['depth']));
$statuses = array_column($events, 0);
check('AGENT_STARTED and AGENT_COMPLETED were emitted', in_array(Status::AGENT_STARTED, $statuses, true) && in_array(Status::AGENT_COMPLETED, $statuses, true));
check('the agent\'s tool call shows up tagged', count(array_filter($events, fn ($e) => $e[0] === Status::TOOL_COMPLETED && ($e[1]['agent'] ?? null) === 'billing')) === 1);

// ─── 3. Limits ───────────────────────────────────────────────────────────────
echo "\n3. Limits on agent calls\n";
$subCalls = 0;
$counting = client('gpt-4o-mini', [text('a', 1, 1), text('b', 1, 1), text('c', 1, 1)]);
$worker = new AgentTool('worker', 'Does work.', $counting, 'You do work.');
$worker->setRunHooks(function () use (&$subCalls): void
{
    $subCalls++;
}, null);
$parent = client('gpt-4o', [toolCalls([['w1', 'worker'], ['w2', 'worker'], ['w3', 'worker']], 10, 5), text('done', 10, 5)], $events);

$response = $parent->chat($question, [ChatOption::TOOLS => [$worker], ChatOption::MAX_AGENT_CALLS => 2] + $tools);
$limit = array_values(array_filter($events, fn ($e) => $e[0] === Status::AGENT_LIMIT_REACHED));

check('only 2 of the 3 agent calls ran', $subCalls === 2 && count($response->getNestedRuns()) === 2);
check('AGENT_LIMIT_REACHED says which limit (calls, max 2)', count($limit) === 1 && $limit[0][1]['limit'] === 'calls' && $limit[0][1]['max'] === 2);
check('the request still finished', $response->getMessage()->getContent() === 'done');

try {
    $parent->chat($question, [ChatOption::RUN_CONTEXT => RunContext::root(null, new RunStats(0))->child()]);
    check('a nested chat() past the depth limit throws', false);
} catch (RunLimitException $e) {
    check('a nested chat() past the depth limit throws RunLimitException', $e->getLimit() === 'depth');
}

// ─── 4. The agent's answer ends the request ──────────────────────────────────
echo "\n4. Ending the request with the agent's answer\n";
$specialist = new AgentTool('specialist', 'Answers fully.', client('gpt-4o-mini', [text('The complete specialist answer.', 50, 20, 'gpt-4o-mini')]), 'x', finalAnswer: true);
$run = RunContext::root();
$parent = client('gpt-4o', [toolCalls([['s1', 'specialist']], 100, 10)]);

$response = $parent->chat($question, [ChatOption::TOOLS => [$specialist], ChatOption::RUN_CONTEXT => $run] + $tools);

check('the answer is the specialist\'s text', $response->getMessage()->getContent() === 'The complete specialist answer.');
check('finish reason is tool_final', $response->getFinishReason() === ChatResponse::FINISH_TOOL_FINAL);
check('the parent sent 1 request, not 2', $run->getTrace()->getRequestCount() === 1);

$report = new Tool('report', 'Builds the report.', ['type' => 'object', 'properties' => new stdClass()], fn (): ToolResponse => ToolResponse::final('Report: all good.'));
$response = client('gpt-4o', [toolCalls([['r1', 'report']], 10, 1)])->chat($question, [ChatOption::TOOLS => [$report]] + $tools);
check('any tool can return ToolResponse::final()', $response->getMessage()->getContent() === 'Report: all good.');

// ─── 5. Tools per request and run hooks ──────────────────────────────────────
echo "\n5. Tools chosen per request, hooks around each run\n";
$adminTool = new Tool('issue_refund', 'Issues a refund.', ['type' => 'object', 'properties' => new stdClass()], fn (): string => 'refunded');
$isAdmin = false;
$scope = [];
$agentClient = client('gpt-4o-mini', [text('ok', 1, 1), text('ok', 1, 1)]);
$agent = new AgentTool('billing', 'Billing.', $agentClient, new AgentProfile(identity: 'x', tools: [$invoiceLookup]));
$agent->setToolsResolver(function (array $arguments, RunContext $run) use (&$isAdmin, $invoiceLookup, $adminTool): array
{
    return $isAdmin ? [$invoiceLookup, $adminTool] : [$invoiceLookup];
});
$agent->setRunHooks(
    function () use (&$scope): void
    {
        $scope[] = 'billing';
    },
    function (array $arguments, RunContext $run, ?RunResult $result, ?Throwable $error) use (&$scope): void
    {
        array_pop($scope);
    }
);
$seenTools = [];
$agentClient->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context) use (&$seenTools): void
{
    if ($status === Status::PREPARING) {
        $seenTools[] = $context['tool_count'];
    }
}));

$agent->execute(['task' => 'as a guest']);
$isAdmin = true;
$agent->execute(['task' => 'as an admin']);

check('a guest gets 1 tool, an admin gets 2', $seenTools === [1, 2]);
check('the after hook restored the scope', $scope === []);

// ─── 6. Your own tool that calls chat() ──────────────────────────────────────
echo "\n6. A tool of your own that starts a nested chat()\n";
$summarizer = new class implements RunAwareToolInterface
{
    public OpenAIClient $client;

    public function execute(array $arguments): string|ToolResponse {
        return 'not used by the loop';
    }

    public function executeInRun(array $arguments, RunContext $run): string|ToolResponse {
        return $this->client->chat(
            [new Message('user', 'Summarize the ticket.')],
            [ChatOption::RUN_CONTEXT => $run->child()]
        )->getMessage()->getContent();
    }

    public function getDescription(): string {
        return 'Summarizes the ticket.';
    }

    public function getName(): string {
        return 'summarize';
    }

    public function getParameters(): array {
        return ['type' => 'object', 'properties' => new stdClass()];
    }
};
$parent = client('gpt-4o', [toolCalls([['t1', 'summarize']], 10, 1), text('Short summary.', 5, 1), text('Here is the summary.', 10, 1)], $events);
$summarizer->client = $parent;

$response = $parent->chat($question, [ChatOption::TOOLS => [$summarizer]] + $tools);
$nested = array_filter($events, fn ($e) => ($e[1]['depth'] ?? null) === 1);

check('the nested chat() is tagged with depth 1 and the calling tool', count($nested) > 0 && array_values($nested)[0][1]['parent_tool_call_id'] === 't1');
check('it is not an agent, so it has no agent name', !isset(array_values($nested)[0][1]['agent']));
check('the request finished with the model\'s answer', $response->getMessage()->getContent() === 'Here is the summary.');

echo "\n".($failures === 0 ? "All checks passed.\n" : "{$failures} check(s) failed.\n");
exit($failures === 0 ? 0 : 1);
