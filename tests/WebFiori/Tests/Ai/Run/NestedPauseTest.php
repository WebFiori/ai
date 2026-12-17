<?php

namespace WebFiori\Tests\Ai\Run;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\CallbackStatusEmitter;
use WebFiori\Ai\ChatOption;
use WebFiori\Ai\Http\FakeHttpClient;
use WebFiori\Ai\Http\HttpResponse;
use WebFiori\Ai\Message;
use WebFiori\Ai\Provider\OpenAI\OpenAIClient;
use WebFiori\Ai\Provider\OpenAI\OpenAIClientConfig;
use WebFiori\Ai\Run\RunContext;
use WebFiori\Ai\Status;
use WebFiori\Ai\Tool\AgentTool;
use WebFiori\Ai\Tool\Tool;
use WebFiori\Ai\Tool\ToolResponse;

/**
 * A question asked inside a nested agent run (ADR-0066 section 8, #222).
 *
 * The first version pauses only the top-level run.
 */
class NestedPauseTest extends TestCase {
    public function testAQuestionInsideAnAgentFailsThatCallAndTheRunGoesOn(): void {
        $events = [];
        $logs = [];
        $asked = new Tool('choose', 'choose', ['type' => 'object', 'properties' => new \stdClass()], fn (): ToolResponse => ToolResponse::needsInput('Which team?'));
        [$sub, $subHttp] = $this->client([$this->toolCalls('s1', 'choose'), $this->text('I need to know the team.')]);
        $sub->setLogCallback(function (string $level, string $message, array $context) use (&$logs): void {
            $logs[] = [$level, $message, $context];
        });
        $agent = new AgentTool('router', 'Routes', $sub, 'x', options: [ChatOption::TOOLS => [$asked], ChatOption::AUTO_EXECUTE_TOOLS => true]);
        [$parent, $parentHttp] = $this->client([$this->toolCalls('p1', 'router', '{"task":"route"}'), $this->text('Which team should handle it?')]);
        $parent->setStatusEmitter(new CallbackStatusEmitter(function (string $status, array $context) use (&$events): void {
            $events[] = [$status, $context];
        }));

        $response = $parent->chat([new Message('user', 'Help')], [ChatOption::TOOLS => [$agent], ChatOption::AUTO_EXECUTE_TOOLS => true]);

        $this->assertFalse($response->isPaused());
        $this->assertSame('Which team should handle it?', $response->getMessage()->getContent());
        $result = json_decode($this->body($subHttp, 1)['messages'][3]['content'], true);
        $this->assertSame("Tool 'choose' asked the user a question, but pausing inside an agent is not supported yet. Ask the user in your answer instead.", $result['error']);

        $failed = array_values(array_filter($events, fn ($e) => $e[0] === Status::TOOL_FAILED));
        $this->assertCount(1, $failed);
        $this->assertSame(Status::TOOL_ERROR_INPUT_NOT_SUPPORTED, $failed[0][1]['error_type']);
        $this->assertSame($result['error'], $failed[0][1]['error']);
        $this->assertSame(1, $failed[0][1]['depth']);
        $this->assertSame([], array_filter($events, fn ($e) => $e[0] === Status::PAUSED || ($e[0] === Status::TOOL_COMPLETED && isset($e[1]['needs_input']))));

        $debug = array_values(array_filter($logs, fn ($l) => $l[1] === 'Tool asked the user inside a nested run'));
        $this->assertSame(['debug', ['tool' => 'choose', 'tool_call_id' => 's1', 'depth' => 1]], [$debug[0][0], $debug[0][2]]);
        $this->assertCount(2, $parentHttp->getRequests());
    }

    public function testAQuestionInARunWithANestedContextFailsThatCall(): void {
        $asked = new Tool('choose', 'choose', ['type' => 'object', 'properties' => new \stdClass()], fn (): ToolResponse => ToolResponse::needsInput('Which team?'));
        [$client, $http] = $this->client([$this->toolCalls('s1', 'choose'), $this->text('ok')]);

        $response = $client->chat([new Message('user', 'Hi')], [
            ChatOption::TOOLS => [$asked],
            ChatOption::AUTO_EXECUTE_TOOLS => true,
            ChatOption::RUN_CONTEXT => RunContext::root()->child('agent'),
        ]);

        $this->assertFalse($response->isPaused());
        $this->assertStringContainsString('not supported yet', $this->body($http, 1)['messages'][2]['content']);
    }

    public function testTheErrorTypeConstant(): void {
        $this->assertSame('input_not_supported', Status::TOOL_ERROR_INPUT_NOT_SUPPORTED);
    }

    private function body(FakeHttpClient $http, int $i): array {
        return json_decode($http->getRequests()[$i]->getBody(), true);
    }

    private function client(array $responses): array {
        $http = new FakeHttpClient();

        foreach ($responses as $response) {
            $http->addResponse($response);
        }
        $client = new OpenAIClient(new OpenAIClientConfig(apiKey: 'k', model: 'gpt-4o'));
        $client->setHttpClient($http);

        return [$client, $http];
    }

    private function text(string $text): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
        ]));
    }

    private function toolCalls(string $id, string $name, string $arguments = '{}'): HttpResponse {
        return new HttpResponse(200, [], json_encode([
            'model' => 'gpt-4o',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => $arguments]],
            ]], 'finish_reason' => 'tool_calls']],
        ]));
    }
}
