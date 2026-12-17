<?php

/**
 * Live Test 22: Suspend and resume the tool loop (ADR-0066, #222)
 *
 * A tool asks the user a question, the run pauses, and a resume continues it
 * with the answer, against real models:
 *
 *   - Anthropic and Gemini: pause, store the signed state as JSON, resume, and
 *     the model's answer uses the user's answer;
 *   - a confirmation that acts only in executeWithAnswer(), with the original
 *     arguments, after asking again on an unclear answer;
 *   - streamChat(): pause, then resume and stream the rest;
 *   - a state paused by chat() resumed through streamChat().
 *
 * Usage:
 *   source keys/env.sh && php live/22-suspend-resume.php
 */

require_once __DIR__.'/helpers.php';

use WebFiori\Ai\ChatOption;
use WebFiori\Ai\ChatResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\AbstractClient;
use WebFiori\Ai\Run\PausedRun;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Tool\InputAwareToolInterface;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolResponse;

section('Suspend and resume the tool loop');

const RESUME_KEY = 'live-test-signing-key-0123456789abcdef';

function chooseTeamTool(): Tool {
    return new Tool(
        'choose_team',
        'Ask the user which support team should handle the request. Call it before answering.',
        ['type' => 'object', 'properties' => ['reason' => ['type' => 'string', 'description' => 'Why the choice is needed']]],
        fn (): ToolResponse => ToolResponse::needsInput('Which team should handle this?', ['billing', 'technical'])
    );
}

function supportMessages(): array {
    return [
        new Message('system', 'You are a support assistant. Always call choose_team first. After it returns, reply with one short sentence that names the chosen team.'),
        new Message('user', 'I was charged twice for my order.'),
    ];
}

/**
 * Pauses on choose_team, stores the signed state as JSON, and resumes with "billing".
 */
function pauseAndResume(AbstractClient $client): bool {
    $options = [ChatOption::TOOLS => [chooseTeamTool()], ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::MAX_TOKENS => 200];

    $paused = $client->chat(supportMessages(), $options);

    if (!$paused->isPaused()) {
        echo '    → not paused: '.$paused->getMessage()->getContent()."\n";

        return false;
    }
    $stored = json_encode($paused->getPausedRun()->toArray(RESUME_KEY));

    $response = $client->chat([], $options + [
        ChatOption::RESUME => json_decode($stored, true),
        ChatOption::RESUME_ANSWER => 'billing',
        ChatOption::RESUME_SIGNING_KEY => RESUME_KEY,
        ChatOption::RESUME_MAX_AGE => 600,
    ]);
    $text = trim($response->getMessage()->getContent());
    echo "    → {$text} (tokens: {$response->getUsage()?->getTotalTokens()})\n";

    return !$response->isPaused() && stripos($text, 'billing') !== false
        && $response->getUsage()->getTotalTokens() > $paused->getUsage()->getTotalTokens();
}

run('Anthropic: pause, store a signed state, resume with the answer', fn () => pauseAndResume(anthropicClient()));

run('Gemini: pause, store a signed state, resume with the answer', fn () => pauseAndResume(gemini2Client()));

run('Anthropic: confirm before acting, asking again on an unclear answer', function ()
{
    $tool = new class implements InputAwareToolInterface
    {
        public array $deleted = [];

        public function execute(array $arguments): string|ToolResponse {
            return ToolResponse::needsInput("Delete records older than {$arguments['before']}?", ['yes', 'no']);
        }

        public function executeWithAnswer(array $arguments, string $answer, RunContext $run): string|ToolResponse {
            if ($answer !== 'yes' && $answer !== 'no') {
                return ToolResponse::needsInput('Please answer yes or no.', ['yes', 'no']);
            }

            if ($answer === 'yes') {
                $this->deleted[] = $arguments['before'];
            }

            return $answer === 'yes' ? "Deleted 42 records older than {$arguments['before']}." : 'Cancelled.';
        }

        public function getDescription(): string {
            return 'Delete records older than a date (YYYY-MM-DD).';
        }

        public function getName(): string {
            return 'delete_records';
        }

        public function getParameters(): array {
            return ['type' => 'object', 'properties' => ['before' => ['type' => 'string']], 'required' => ['before']];
        }
    };
    $client = anthropicClient();
    $options = [ChatOption::TOOLS => [$tool], ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::MAX_TOKENS => 200];

    $paused = $client->chat([new Message('user', 'Delete all records older than 2024-01-01, then tell me how many were deleted.')], $options);
    $again = $client->resume($paused->getPausedRun(), 'hmm', $options);
    $response = $client->resume($again->getPausedRun(), 'yes', $options);
    echo '    → asked: '.$paused->getPausedRun()->getPendingInputs()[0]->getQuestion().' / '.trim($response->getMessage()->getContent())."\n";

    return $paused->isPaused() && $again->isPaused() && $tool->deleted === ['2024-01-01'] && str_contains($response->getMessage()->getContent(), '42');
});

run('Anthropic: streamChat() pauses and a resume streams the rest', function ()
{
    $client = anthropicClient();
    $options = [ChatOption::TOOLS => [chooseTeamTool()], ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::MAX_TOKENS => 200];
    $tokens = '';
    $completed = null;
    $onToken = function (string $t) use (&$tokens): void
    {
        $tokens .= $t;
    };
    $onComplete = function (ChatResponse $r) use (&$completed): void
    {
        $completed = $r;
    };

    $client->streamChat(supportMessages(), $onToken, $onComplete, null, $options);
    $paused = $completed;
    $pausedTokens = $tokens;
    $client->streamChat([], $onToken, $onComplete, null, $options + [ChatOption::RESUME => $paused->getPausedRun(), ChatOption::RESUME_ANSWER => 'technical']);
    echo '    → streamed: '.trim($tokens)."\n";

    return $paused->isPaused() && $pausedTokens === '' && !$completed->isPaused() && stripos($tokens, 'technical') !== false;
});

run('Gemini: a state paused by chat() resumes through streamChat()', function ()
{
    $client = gemini2Client();
    $options = [ChatOption::TOOLS => [chooseTeamTool()], ChatOption::AUTO_EXECUTE_TOOLS => true, ChatOption::MAX_TOKENS => 200];
    $paused = $client->chat(supportMessages(), $options)->getPausedRun();
    $tokens = '';

    $client->streamChat([], function (string $t) use (&$tokens): void
    {
        $tokens .= $t;
    }, null, null, $options + [ChatOption::RESUME => PausedRun::fromArray($paused->toArray()), ChatOption::RESUME_ANSWER => 'billing']);
    echo '    → streamed: '.trim($tokens)."\n";

    return stripos($tokens, 'billing') !== false;
});
