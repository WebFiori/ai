<?php

/**
 * Live Test 23: A time budget for a run (ADR-0067, #238)
 *
 * A slow tool spends a small budget, and the run still answers, against real models:
 *
 *   - Anthropic and Gemini: the soft stop. The model is asked once more without
 *     tools, and the finish reason is time_limit;
 *   - Gemini streaming: the final answer streams, with finish reason time_limit;
 *   - a Gemini parent whose Gemini agent spends the budget: the agent is cut
 *     short and marked, and the parent answers;
 *   - the hard stop: a cancellation token with a deadline aborts the run.
 *
 * Usage:
 *   source keys/env.sh && php live/23-run-time-budget.php
 */

require_once __DIR__.'/helpers.php';

use WebFiori\Ai\Cancellation\CancellationTokenSource;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Exception\OperationCancelledException;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\AbstractClient;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\Tool;

section('A time budget for a run');

// The tools take an argument: a streamed Google call without one is replayed
// wrongly (#240).
const CUSTOMER_PARAMETERS = [
    'type' => 'object',
    'properties' => ['customer' => ['type' => 'string', 'description' => 'The customer name']],
    'required' => ['customer'],
];

/**
 * A report tool that takes longer than the budgets of these tests.
 */
function slowReportTool(): Tool {
    return new Tool(
        'slow_report',
        'Builds the sales report. It is slow. Call it first, and call lookup_customer in the same turn.',
        CUSTOMER_PARAMETERS,
        function (): string
        {
            sleep(6);

            return 'Sales report: 3 open invoices.';
        }
    );
}

function lookupCustomerTool(): Tool {
    return new Tool(
        'lookup_customer',
        'Looks up the customer. Call it in the same turn as slow_report.',
        CUSTOMER_PARAMETERS,
        fn (): string => 'Customer: Acme.'
    );
}

function reportMessages(): array {
    return [
        new Message('system', 'You are a sales assistant. Always call slow_report and lookup_customer together with customer "Acme", then answer in one short sentence with what you know.'),
        new Message('user', 'Give me a short report on Acme.'),
    ];
}

function softStop(AbstractClient $client): bool {
    $response = $client->chat(reportMessages(), [
        ChatOption::TOOLS => [slowReportTool(), lookupCustomerTool()],
        ChatOption::AUTO_EXECUTE_TOOLS => true,
        ChatOption::RUN_TIME_LIMIT => 1,
        ChatOption::MAX_TOKENS => 300,
    ]);
    $text = trim($response->getMessage()->getContent());
    echo "    → {$text} (finish: {$response->getFinishReason()}, tokens: {$response->getUsage()?->getTotalTokens()})\n";

    return $response->getFinishReason() === ChatResponse::FINISH_TIME_LIMIT && $text !== '' && !$response->hasToolCalls();
}

run('Anthropic: a spent budget ends with an answer and finish reason time_limit', fn () => softStop(anthropicClient()));

run('Gemini: a spent budget ends with an answer and finish reason time_limit', fn () => softStop(gemini2Client()));

run('Gemini: streaming streams the final answer after the budget', function ()
{
    $tokens = '';
    $completed = null;

    gemini2Client()->streamChat(reportMessages(), function (string $t) use (&$tokens): void
    {
        $tokens .= $t;
    }, function (ChatResponse $r) use (&$completed): void
    {
        $completed = $r;
    }, null, [
        ChatOption::TOOLS => [slowReportTool(), lookupCustomerTool()],
        ChatOption::AUTO_EXECUTE_TOOLS => true,
        ChatOption::RUN_TIME_LIMIT => 1,
        ChatOption::MAX_TOKENS => 300,
    ]);
    echo '    → streamed: '.trim($tokens)." (finish: {$completed?->getFinishReason()})\n";

    return $completed !== null && $completed->getFinishReason() === ChatResponse::FINISH_TIME_LIMIT && trim($tokens) !== '';
});

run('Gemini parent, Gemini agent: the agent that spends the budget is cut short and marked', function ()
{
    // The agent's slow tool takes 6 seconds, so it spends the budget of 8 seconds
    // unless the parent's own request already did.
    $agent = new AgentTool(
        'reporter',
        'Builds the sales report for a customer. Always use it.',
        gemini2Client(),
        'You build sales reports. Always call slow_report and lookup_customer together with customer "Acme", then answer in one sentence.',
        options: [ChatOption::TOOLS => [slowReportTool(), lookupCustomerTool()], ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::MAX_TOKENS => 300]
    );

    $response = gemini2Client()->chat([
        new Message('system', 'You are a sales assistant. Delegate the report to the reporter agent, then answer in one short sentence.'),
        new Message('user', 'Give me a short report on Acme.'),
    ], [
        ChatOption::TOOLS => [$agent],
        ChatOption::AUTO_EXECUTE_TOOLS => true,
        ChatOption::RUN_TIME_LIMIT => 8,
        ChatOption::MAX_TOKENS => 300,
    ]);
    $runs = $response->getNestedRuns();
    echo '    → '.trim($response->getMessage()->getContent())." (finish: {$response->getFinishReason()}, agent time-limited: ".json_encode($runs[0]?->isTimeLimited()).")\n";

    return $response->getFinishReason() === ChatResponse::FINISH_TIME_LIMIT && count($runs) === 1 && $runs[0]->isTimeLimited();
});

run('The hard stop: a cancellation token with a deadline aborts the run', function ()
{
    $deadline = microtime(true) + 1;
    $source = new CancellationTokenSource(fn (): bool => microtime(true) > $deadline, 0);

    try {
        gemini2Client()->chat(reportMessages(), [
            ChatOption::TOOLS => [slowReportTool(), lookupCustomerTool()],
            ChatOption::AUTO_EXECUTE_TOOLS => true,
            ChatOption::CANCELLATION_TOKEN => $source->getToken(),
            ChatOption::MAX_TOKENS => 300,
        ]);
    } catch (OperationCancelledException $e) {
        echo "    → aborted: {$e->getMessage()}\n";

        return true;
    }

    return false;
});
