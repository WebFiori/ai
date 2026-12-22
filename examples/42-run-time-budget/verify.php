<?php

/**
 * Example 42: A Time Budget for a Run — Verification
 *
 * Run: php examples/42-run-time-budget/verify.php
 *
 * A host that has a request limit of its own can give a run a soft time budget.
 * When it is spent, the run starts no new work and still answers. Uses
 * FakeHttpClient (no API key, no network) and short sleeps. Shows (ADR-0067):
 *   1. The soft stop: skipped tools, one final request without tools
 *   2. The time left, for the tools of a run
 *   3. Agents: skipped when the budget is spent, cut short with a note
 *   4. A pause: one budget per call, or one for the whole run
 *   5. The hard stop: a CancellationToken with a deadline
 *   6. Streaming
 */
require_once __DIR__.'/../../vendor/autoload.php';

use WebFiori\Ai\Cancellation\CancellationTokenSource;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Exception\OperationCancelledException;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Run\RunTimeScope;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\RunAwareToolInterface;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolResponse;

echo "=== Run Time Budget Verification ===\n\n";

$failures = 0;

function check(string $label, bool $ok): void {
    global $failures;
    echo ($ok ? '  ✅ ' : '  ❌ ').$label."\n";

    if (!$ok) {
        $failures++;
    }
}

function toolCalls(array $calls, string $text = ''): HttpResponse {
    $toolCalls = array_map(fn (array $c): array => ['id' => $c[0], 'type' => 'function', 'function' => ['name' => $c[1], 'arguments' => $c[2] ?? '{}']], $calls);

    return new HttpResponse(200, [], json_encode([
        'model' => 'gpt-4o',
        'choices' => [['message' => ['role' => 'assistant', 'content' => $text, 'tool_calls' => $toolCalls], 'finish_reason' => 'tool_calls']],
        'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 10],
    ]));
}

function answer(string $text): HttpResponse {
    return new HttpResponse(200, [], json_encode([
        'model' => 'gpt-4o',
        'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 20],
    ]));
}

function client(array $responses): array {
    $http = new FakeHttpClient();

    foreach ($responses as $response) {
        $http->addResponse($response);
    }
    $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'test-key', model: 'gpt-4o'));
    $client->setHttpClient($http);

    return [$client, $http];
}

function body(FakeHttpClient $http, int $i): array {
    return json_decode($http->getRequests()[$i]->getBody(), true);
}

$noArguments = ['type' => 'object', 'properties' => new stdClass()];

// A tool that takes longer than the budget of this example.
$slow = new Tool('slow_report', 'A report that takes a while', $noArguments, function (): string
{
    usleep(60000);

    return 'Report: 3 open invoices.';
});
$cheap = new Tool('lookup_customer', 'Look up a customer', $noArguments, fn (): string => 'Customer: Acme.');

// ---- 1. The soft stop ------------------------------------------------------------------------

echo "1. The soft stop\n";

[$client, $http] = client([
    toolCalls([['call_1', 'slow_report'], ['call_2', 'lookup_customer']], 'Let me look.'),
    answer('There are 3 open invoices. I could not look up the customer in time.'),
]);
$events = [];
$client->setStatusEmitter(new WebFiori\Ai\CallbackStatusEmitter(function (string $status, array $context) use (&$events): void
{
    $events[] = [$status, $context];
}));

// RUN_TIME_LIMIT is in seconds. The budget of this example is 50 ms.
$response = $client->chat([new Message('user', 'Report on Acme.')], [
    ChatOption::TOOLS => [$slow, $cheap],
    ChatOption::AUTO_EXECUTE_TOOLS => true,
    ChatOption::RUN_TIME_LIMIT => 0.05,
]);

$toolResults = array_slice(body($http, 1)['messages'], 2);
check('the call after the spent budget was not run, and the model was told', str_contains($toolResults[1]['content'], 'The time limit of 0.05 seconds was reached, so this tool was not run.'));
check('the first call ran', $toolResults[0]['content'] === 'Report: 3 open invoices.');
check('the final request offers no tools', !array_key_exists('tools', body($http, 1)));
check('the run still answers, with finish reason time_limit', $response->getFinishReason() === ChatResponse::FINISH_TIME_LIMIT
    && str_contains($response->getMessage()->getContent(), '3 open invoices'));
check('the usage covers both requests', $response->getUsage()->getPromptTokens() === 130);
$reached = array_values(array_filter($events, fn (array $e): bool => $e[0] === Status::TIME_LIMIT_REACHED));
check('TIME_LIMIT_REACHED is emitted once, with the budget', count($reached) === 1 && $reached[0][1]['limit_seconds'] === 0.05);

// ---- 2. The time left --------------------------------------------------------------------------

echo "\n2. The time left\n";

// A tool that starts its own request can choose a timeout that fits.
$seen = [];
$probe = new class($seen) implements RunAwareToolInterface
{
    public function __construct(private array &$seen) {
    }

    public function execute(array $arguments): string|ToolResponse {
        return 'x';
    }

    public function executeInRun(array $arguments, RunContext $run): string|ToolResponse {
        $this->seen[] = $run->getRemainingSeconds();

        return 'probed';
    }

    public function getDescription(): string {
        return 'Reports the time left';
    }

    public function getName(): string {
        return 'probe';
    }

    public function getParameters(): array {
        return ['type' => 'object', 'properties' => new stdClass()];
    }
};
[$client] = client([toolCalls([['call_1', 'probe']]), answer('ok')]);
$client->chat([new Message('user', 'Hi')], [ChatOption::TOOLS => [$probe], ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::RUN_TIME_LIMIT => 30]);

check('a tool sees the seconds left of the budget', $seen[0] > 29.0 && $seen[0] <= 30.0);

[$client] = client([toolCalls([['call_1', 'probe']]), answer('ok')]);
$seen = [];
$client->chat([new Message('user', 'Hi')], [ChatOption::TOOLS => [$probe], ChatOption::AUTO_EXECUTE_TOOLS => true]);
check('without a budget there is nothing to see', $seen === [null]);

// ---- 3. Agents ---------------------------------------------------------------------------------

echo "\n3. Agents\n";

// The budget is shared by the nested runs. Only the top-level run asks the model
// once more, so the overshoot is one request whatever the depth.
$agentHttp = new FakeHttpClient();
$agentHttp->addResponse(toolCalls([['a1', 'slow_report'], ['a2', 'lookup_customer']], 'The report so far: 3 open invoices.'));
$agentHttp->addResponse(answer('never sent'));
$agentClient = new OpenAIClient(new OpenAIClientConfig(apiKey: 'test-key', model: 'gpt-4o'));
$agentClient->setHttpClient($agentHttp);
$billing = new AgentTool('billing', 'Answers billing questions', $agentClient, 'You are a billing specialist.', options: [
    ChatOption::TOOLS => [$slow, $cheap],
    ChatOption::AUTO_EXECUTE_TOOLS => true,
]);
$collectionsHttp = new FakeHttpClient();
$collectionsClient = new OpenAIClient(new OpenAIClientConfig(apiKey: 'test-key', model: 'gpt-4o'));
$collectionsClient->setHttpClient($collectionsHttp);
$collections = new AgentTool('collections', 'Handles overdue invoices', $collectionsClient, 'You handle collections.');

[$client, $http] = client([
    toolCalls([['call_1', 'billing', '{"task":"Report on Acme"}'], ['call_2', 'collections', '{"task":"Chase Acme"}']]),
    answer('Billing found 3 open invoices, but the review was cut short.'),
]);
$events = [];
$client->setStatusEmitter(new WebFiori\Ai\CallbackStatusEmitter(function (string $status, array $context) use (&$events): void
{
    $events[] = [$status, $context];
}));

$response = $client->chat([new Message('user', 'Review Acme.')], [
    ChatOption::TOOLS => [$billing, $collections],
    ChatOption::AUTO_EXECUTE_TOOLS => true,
    ChatOption::RUN_TIME_LIMIT => 0.05,
]);

check('the agent made no request after the budget', count($agentHttp->getRequests()) === 1);
$agentResult = body($http, 1)['messages'][2]['content'];
$skipped = body($http, 1)['messages'][3]['content'];
check('the parent got its text with a note', str_starts_with($agentResult, 'The report so far: 3 open invoices.')
    && str_contains($agentResult, 'stopped at the time limit of 0.05 seconds'));
check('the run reports the agent as time-limited', $response->getNestedRuns()[0]->isTimeLimited());
check('only the top-level run asked once more, without tools', !array_key_exists('tools', body($http, 1)) && count($http->getRequests()) === 2);
$limit = array_values(array_filter($events, fn (array $e): bool => $e[0] === Status::AGENT_LIMIT_REACHED));
check('the next agent was not started, and the limit says why', count($collectionsHttp->getRequests()) === 0
    && $limit[0][1]['agent'] === 'collections' && $limit[0][1]['limit'] === 'time' && str_contains($skipped, 'was not run'));
check('the finish reason is time_limit', $response->getFinishReason() === ChatResponse::FINISH_TIME_LIMIT
    && $response->getMessage()->getContent() === 'Billing found 3 open invoices, but the review was cut short.');

// ---- 4. A pause ----------------------------------------------------------------------------------

echo "\n4. A pause\n";

// Suspend and resume (example 41) makes a run span several calls. The scope says
// what the budget covers.
$ask = new class implements WebFiori\Ai\Tool\InputAwareToolInterface
{
    public ?float $left = null;

    public function execute(array $arguments): string|ToolResponse {
        return ToolResponse::needsInput('Continue?');
    }

    public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
        $this->left = $run->getRemainingSeconds();

        return 'continued';
    }

    public function getDescription(): string {
        return 'Ask the user';
    }

    public function getName(): string {
        return 'ask';
    }

    public function getParameters(): array {
        return ['type' => 'object', 'properties' => new stdClass()];
    }
};
$options = [ChatOption::TOOLS => [$ask], ChatOption::AUTO_EXECUTE_TOOLS => true];
[$client] = client([toolCalls([['call_1', 'ask']])]);
$paused = $client->chat([new Message('user', 'Hi')], $options + [ChatOption::RUN_TIME_LIMIT => 60])->getPausedRun();
$data = $paused->toArray();
check('a pause records the time the run worked', $data['time_used'] >= 0.0 && $data['time_used'] < 1.0);

// Pretend the run had already worked for 50 seconds.
$data['time_used'] = 50.0;

[$client] = client([answer('ok')]);
$client->resume(WebFiori\Ai\Run\PausedRun::fromArray($data), 'yes', $options + [ChatOption::RUN_TIME_LIMIT => 60]);
check('scope CALL (default): a new budget for the call', $ask->left > 59.0);

[$client] = client([answer('ok')]);
$client->resume(WebFiori\Ai\Run\PausedRun::fromArray($data), 'yes', $options + [ChatOption::RUN_TIME_LIMIT => 60, ChatOption::RUN_TIME_SCOPE => RunTimeScope::RUN]);
check('scope RUN: what is left of one budget for the whole run', $ask->left > 9.0 && $ask->left <= 10.0);

// ---- 5. The hard stop ----------------------------------------------------------------------------

echo "\n5. The hard stop\n";

// The budget is soft: nothing in flight is interrupted. To abort a request, and
// to stop at a moment the run must not pass, give the run a CancellationToken
// with a deadline. It ends with an exception and no answer.
$deadline = microtime(true) + 0.05;
$source = new CancellationTokenSource(fn (): bool => microtime(true) > $deadline, 0);
[$client, $http] = client([toolCalls([['call_1', 'slow_report']]), answer('never')]);

try {
    $client->chat([new Message('user', 'Report.')], [
        ChatOption::TOOLS => [$slow],
        ChatOption::AUTO_EXECUTE_TOOLS => true,
        ChatOption::CANCELLATION_TOKEN => $source->getToken(),
    ]);
    check('the run was aborted', false);
} catch (OperationCancelledException $e) {
    check('the run was aborted, with no final request', count($http->getRequests()) === 1);
}

// A host would set the soft budget a little under the hard limit, so a run
// normally ends with an answer and the hard stop is the last resort.

// ---- 6. Streaming --------------------------------------------------------------------------------

echo "\n6. Streaming\n";

$http = new FakeHttpClient();
$http->addStreamingChunks([
    'data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'slow_report', 'arguments' => '{}']]]]]]])."\n\n",
    'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]])."\n\n",
    "data: [DONE]\n\n",
]);
$http->addStreamingChunks([
    'data: '.json_encode(['choices' => [['delta' => ['content' => 'Three open invoices.']]]])."\n\n",
    'data: '.json_encode(['choices' => [['delta' => [], 'finish_reason' => 'stop']]])."\n\n",
    "data: [DONE]\n\n",
]);
$client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'test-key', model: 'gpt-4o'));
$client->setHttpClient($http);
$tokens = '';
$completed = null;

$client->streamChat([new Message('user', 'Report.')], function (string $t) use (&$tokens): void
{
    $tokens .= $t;
}, function (ChatResponse $r) use (&$completed): void
{
    $completed = $r;
}, null, [ChatOption::TOOLS => [$slow], ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::RUN_TIME_LIMIT => 0.05]);

check('the final answer streams', $tokens === 'Three open invoices.');
check('onComplete gets finish reason time_limit', $completed->getFinishReason() === ChatResponse::FINISH_TIME_LIMIT);
check('the final request offers no tools', !array_key_exists('tools', body($http, 1)));

echo "\n".($failures === 0 ? "All checks passed.\n" : "{$failures} check(s) failed.\n");
exit($failures === 0 ? 0 : 1);
