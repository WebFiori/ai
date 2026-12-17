<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai\Run;

use WebFiori\Ai\Exception\ResumeStateException;
use WebFiori\Ai\Message;
use WebFiori\Ai\Tool\ToolResult;
use WebFiori\Ai\Usage;

/**
 * The state of a tool loop that paused because a tool asked the user a question.
 *
 * It is a value: the library never stores it. The application keeps
 * {@see toArray()} wherever it keeps sessions and resumes the run later with the
 * answers. The state is sent back to the model as is, so it must be stored where
 * only the application can change it. See ADR-0066.
 *
 * @author Ibrahim
 */
final class PausedRun {
    /**
     * The format version written by {@see toArray()}.
     */
    public const VERSION = 1;

    /**
     * Results of the tool calls of the paused iteration that did not ask.
     *
     * @var array<string, ToolResult>
     */
    private array $completedResults;
    /**
     * Unix time of the pause.
     *
     * @var int
     */
    private int $createdAt;

    /**
     * The tool-loop iteration that paused.
     *
     * @var int
     */
    private int $iteration;

    /**
     * The conversation up to and including the assistant turn that asked.
     *
     * @var Message[]
     */
    private array $messages;

    /**
     * The model the run used.
     *
     * @var string
     */
    private string $model;

    /**
     * Results of the nested agent runs before the pause.
     *
     * @var RunResult[]
     */
    private array $nestedRuns;

    /**
     * The questions the run waits for.
     *
     * @var PendingInput[]
     */
    private array $pendingInputs;

    /**
     * The provider name.
     *
     * @var string
     */
    private string $provider;

    /**
     * The id of the run that paused.
     *
     * @var string
     */
    private string $runId;

    /**
     * Counters and limits of the run tree, from {@see RunStats::toArray()}.
     *
     * @var array<string, mixed>
     */
    private array $stats;

    /**
     * Total usage of the requests before the pause.
     *
     * @var Usage|null
     */
    private ?Usage $usage;

    /**
     * Creates a paused run.
     *
     * @param string $runId The id of the run that paused.
     * @param int $createdAt Unix time of the pause.
     * @param string $provider The provider name.
     * @param string $model The model the run used.
     * @param Message[] $messages The conversation up to and including the assistant turn that asked.
     * @param array<string, ToolResult> $completedResults Results of the calls that did not ask, by tool call id.
     * @param PendingInput[] $pendingInputs The questions. At least one.
     * @param int $iteration The tool-loop iteration that paused.
     * @param Usage|null $usage Total usage of the requests before the pause.
     * @param RunResult[] $nestedRuns Results of the nested agent runs before the pause.
     * @param array<string, mixed> $stats Counters and limits of the run tree.
     *
     * @throws \InvalidArgumentException If there is no pending input.
     */
    public function __construct(
        string $runId,
        int $createdAt,
        string $provider,
        string $model,
        array $messages,
        array $completedResults,
        array $pendingInputs,
        int $iteration,
        ?Usage $usage,
        array $nestedRuns,
        array $stats
    ) {
        if (count($pendingInputs) === 0) {
            throw new \InvalidArgumentException('A paused run needs at least one pending input.');
        }

        $this->runId = $runId;
        $this->createdAt = $createdAt;
        $this->provider = $provider;
        $this->model = $model;
        $this->messages = array_values($messages);
        $this->completedResults = $completedResults;
        $this->pendingInputs = array_values($pendingInputs);
        $this->iteration = $iteration;
        $this->usage = $usage;
        $this->nestedRuns = array_values($nestedRuns);
        $this->stats = $stats;
    }

    /**
     * Reconstructs a paused run from its array form.
     *
     * @param array<string, mixed> $data The data from {@see toArray()}.
     *
     * @return self The paused run.
     *
     * @throws ResumeStateException If the data is not a paused run of a supported version.
     */
    public static function fromArray(array $data): self {
        $version = $data['version'] ?? null;

        if ($version !== self::VERSION) {
            if (is_int($version)) {
                throw new ResumeStateException(ResumeStateException::REASON_UNSUPPORTED_VERSION, "Paused run format version $version is not supported.");
            }

            throw new ResumeStateException(ResumeStateException::REASON_INVALID_FORMAT, 'The data is not a paused run: it has no format version.');
        }

        self::requireType($data, 'run_id', 'string');
        self::requireType($data, 'created_at', 'int');
        self::requireType($data, 'provider', 'string');
        self::requireType($data, 'model', 'string');
        self::requireType($data, 'messages', 'list');
        self::requireType($data, 'completed_results', 'array');
        self::requireType($data, 'pending_inputs', 'list');
        self::requireType($data, 'nested_runs', 'list');
        self::requireType($data, 'stats', 'array');

        if (!is_int($data['iteration'] ?? null) || $data['iteration'] < 1) {
            throw new ResumeStateException(ResumeStateException::REASON_INVALID_FORMAT, "The paused run has no valid 'iteration'.");
        }

        if (count($data['pending_inputs']) === 0) {
            throw new ResumeStateException(ResumeStateException::REASON_INVALID_FORMAT, 'The paused run has no pending input.');
        }

        $items = fn (array $list, string $what): array => array_map(function ($item) use ($what): array
        {
            if (!is_array($item)) {
                throw new ResumeStateException(ResumeStateException::REASON_INVALID_FORMAT, "The paused run has an entry in '$what' that is not an object.");
            }

            return $item;
        }, $list);

        $completed = [];

        foreach ($items($data['completed_results'], 'completed_results') as $id => $result) {
            $completed[(string) $id] = ToolResult::fromArray($result);
        }

        return new self(
            $data['run_id'],
            $data['created_at'],
            $data['provider'],
            $data['model'],
            array_map(fn (array $m): Message => Message::fromArray($m), $items($data['messages'], 'messages')),
            $completed,
            array_map(fn (array $p): PendingInput => PendingInput::fromArray($p), $items($data['pending_inputs'], 'pending_inputs')),
            $data['iteration'],
            is_array($data['usage'] ?? null) ? Usage::fromArray($data['usage']) : null,
            array_map(fn (array $r): RunResult => RunResult::fromArray($r), $items($data['nested_runs'], 'nested_runs')),
            $data['stats']
        );
    }

    /**
     * Returns the results of the tool calls of the paused iteration that did not ask.
     *
     * @return array<string, ToolResult> The results, by tool call id.
     */
    public function getCompletedResults(): array {
        return $this->completedResults;
    }

    /**
     * Returns the Unix time of the pause.
     *
     * @return int The time.
     */
    public function getCreatedAt(): int {
        return $this->createdAt;
    }

    /**
     * Returns the tool-loop iteration that paused.
     *
     * @return int The iteration, starting at 1.
     */
    public function getIteration(): int {
        return $this->iteration;
    }

    /**
     * Returns the conversation up to and including the assistant turn that asked.
     *
     * @return Message[] The messages.
     */
    public function getMessages(): array {
        return $this->messages;
    }

    /**
     * Returns the model the run used.
     *
     * @return string The model.
     */
    public function getModel(): string {
        return $this->model;
    }

    /**
     * Returns the results of the nested agent runs before the pause.
     *
     * @return RunResult[] The results.
     */
    public function getNestedRuns(): array {
        return $this->nestedRuns;
    }

    /**
     * Returns the questions the run waits for.
     *
     * @return PendingInput[] The questions, in tool call order.
     */
    public function getPendingInputs(): array {
        return $this->pendingInputs;
    }

    /**
     * Returns the provider name.
     *
     * @return string The provider.
     */
    public function getProvider(): string {
        return $this->provider;
    }

    /**
     * Returns the id of the run that paused.
     *
     * Applications can record it to resume a state only once.
     *
     * @return string The run id.
     */
    public function getRunId(): string {
        return $this->runId;
    }

    /**
     * Returns the counters and limits of the run tree.
     *
     * @return array<string, mixed> The data of {@see RunStats::toArray()}.
     */
    public function getStats(): array {
        return $this->stats;
    }

    /**
     * Returns the total usage of the requests before the pause.
     *
     * @return Usage|null The usage, or null when none was reported.
     */
    public function getUsage(): ?Usage {
        return $this->usage;
    }

    /**
     * Returns the array form of this paused run.
     *
     * @return array<string, mixed> JSON-safe data.
     */
    public function toArray(): array {
        return [
            'version' => self::VERSION,
            'run_id' => $this->runId,
            'created_at' => $this->createdAt,
            'provider' => $this->provider,
            'model' => $this->model,
            'messages' => array_map(fn (Message $m): array => $m->toArray(), $this->messages),
            'completed_results' => array_map(fn (ToolResult $r): array => $r->toArray(), $this->completedResults),
            'pending_inputs' => array_map(fn (PendingInput $p): array => $p->toArray(), $this->pendingInputs),
            'iteration' => $this->iteration,
            'usage' => $this->usage?->toArray(),
            'nested_runs' => array_map(fn (RunResult $r): array => $r->toArray(), $this->nestedRuns),
            'stats' => $this->stats,
        ];
    }

    /**
     * Checks the type of one field of the array form.
     *
     * @param array<string, mixed> $data The data.
     * @param string $key The field.
     * @param string $type 'string', 'int', 'array' or 'list'.
     *
     * @throws ResumeStateException If the field is missing or of another type.
     */
    private static function requireType(array $data, string $key, string $type): void {
        $value = $data[$key] ?? null;
        $valid = match ($type) {
            'string' => is_string($value),
            'int' => is_int($value),
            'list' => is_array($value) && array_is_list($value),
            default => is_array($value),
        };

        if (!$valid) {
            throw new ResumeStateException(ResumeStateException::REASON_INVALID_FORMAT, "The paused run has no valid '$key'.");
        }
    }
}
