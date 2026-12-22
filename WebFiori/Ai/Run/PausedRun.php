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

use WebFiori\Ai\ChatOption;
use WebFiori\Ai\Exception\InvalidConfigException;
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
 * only the application can change it, or signed: {@see toArray()} with a key adds
 * an HMAC-SHA256 signature that {@see fromArray()} with the key verifies. See
 * ADR-0066.
 *
 * @author Ibrahim
 */
final class PausedRun {
    /**
     * Seconds a state's creation time may be ahead of this server's clock before
     * {@see ChatOption::RESUME_MAX_AGE} rejects it, for servers whose clocks differ.
     */
    public const CLOCK_SKEW = 60;

    /**
     * The shortest signing key, in bytes.
     */
    public const MIN_KEY_LENGTH = 32;

    /**
     * The format version written by {@see toArray()}.
     */
    public const VERSION = 1;

    /**
     * The prefix of a signature.
     */
    private const SIGNATURE_PREFIX = 'hmac-sha256:';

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
     * Seconds the run worked before the pause.
     *
     * @var float
     */
    private float $timeUsed;

    /**
     * Total usage of the requests before the pause.
     *
     * @var Usage|null
     */
    private ?Usage $usage;

    /**
     * Whether the state can be trusted: created by the library, or read from an
     * array whose signature was verified.
     *
     * @var bool
     */
    private bool $verified = true;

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
     * @param float $timeUsed Seconds the run worked before the pause, without the
     *        time spent waiting for the user.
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
        array $stats,
        float $timeUsed = 0.0
    ) {
        $this->timeUsed = $timeUsed;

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
     * With a key, the signature of the data must match it, or one of the keys of
     * a list, so a state changed where it was stored is rejected. Without a key, no
     * signature is checked, and the state is not verified ({@see isVerified()}).
     *
     * @param array<string, mixed> $data The data from {@see toArray()}.
     * @param string|string[]|null $signingKey The key, or a list of keys when keys
     *        rotate. Each key has at least {@see MIN_KEY_LENGTH} bytes.
     *
     * @return self The paused run.
     *
     * @throws ResumeStateException If the data is not a paused run of a supported
     *         version, or its signature is missing or does not match.
     * @throws InvalidConfigException If a key is shorter than 32 bytes or not a string.
     */
    public static function fromArray(array $data, string|array|null $signingKey = null): self {
        $version = $data['version'] ?? null;

        if ($version !== self::VERSION) {
            if (is_int($version)) {
                throw new ResumeStateException(ResumeStateException::REASON_UNSUPPORTED_VERSION, "Paused run format version $version is not supported.");
            }

            throw new ResumeStateException(ResumeStateException::REASON_INVALID_FORMAT, 'The data is not a paused run: it has no format version.');
        }

        if ($signingKey !== null) {
            self::verifySignature($data, self::signingKeys($signingKey));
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

        $state = new self(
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
            $data['stats'],
            self::timeUsedFrom($data)
        );
        $state->verified = $signingKey !== null;

        return $state;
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
     * Returns the seconds the run worked before the pause, without the time spent
     * waiting for the user. Counted against the budget when the resuming call
     * uses {@see RunTimeScope::RUN}.
     *
     * @return float The seconds.
     */
    public function getTimeUsed(): float {
        return $this->timeUsed;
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
     * Returns whether the state can be trusted.
     *
     * True for a state the library created, and for one read by {@see fromArray()}
     * with a key that verified its signature. False for one read without a key.
     *
     * @return bool Whether the state is verified.
     */
    public function isVerified(): bool {
        return $this->verified;
    }

    /**
     * Checks that this state can be resumed under a signing key.
     *
     * Used when a resuming call sets {@see ChatOption::RESUME_SIGNING_KEY} and
     * passes a PausedRun instead of the stored array: a state read without a key
     * was never verified, so it is rejected.
     *
     * @param string|string[] $signingKey The key, or a list of keys.
     *
     * @throws ResumeStateException If the state was read from an array without a key.
     * @throws InvalidConfigException If a key is shorter than 32 bytes or not a string.
     */
    public function requireVerified(string|array $signingKey): void {
        self::signingKeys($signingKey);

        if (!$this->verified) {
            throw new ResumeStateException(
                ResumeStateException::REASON_MISSING_SIGNATURE,
                'The paused run was read without a signing key, so its signature was not checked. '
                .'Pass the stored array in ChatOption::RESUME, or read it with PausedRun::fromArray($data, $key).'
            );
        }
    }

    /**
     * Returns the array form of this paused run.
     *
     * With a key, the array gets a `signature` field: an HMAC-SHA256 of the
     * canonical JSON of every other field (keys sorted, slashes and Unicode not
     * escaped). The key is never part of the array.
     *
     * @param string|string[]|null $signingKey The key, or a list of keys when keys
     *        rotate: the first one signs. Each key has at least
     *        {@see MIN_KEY_LENGTH} bytes.
     *
     * @return array<string, mixed> JSON-safe data.
     *
     * @throws InvalidConfigException If a key is shorter than 32 bytes or not a string.
     */
    public function toArray(string|array|null $signingKey = null): array {
        $data = [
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
            'time_used' => $this->timeUsed,
        ];

        if ($signingKey !== null) {
            $data['signature'] = self::sign($data, self::signingKeys($signingKey)[0]);
        }

        return $data;
    }

    /**
     * Returns the canonical JSON of the data, without its signature.
     *
     * The data goes through JSON once first, so a state stored as JSON and read
     * back gives the same text as the state it came from.
     *
     * @param array<string, mixed> $data The data.
     *
     * @return string The JSON.
     */
    private static function canonicalJson(array $data): string {
        unset($data['signature']);

        return json_encode(
            self::sortKeys(json_decode(json_encode($data, JSON_THROW_ON_ERROR), true)),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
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

    /**
     * Returns the signature of the data under one key.
     *
     * @param array<string, mixed> $data The data.
     * @param string $key The key.
     *
     * @return string The signature, with its prefix.
     */
    private static function sign(array $data, string $key): string {
        return self::SIGNATURE_PREFIX.hash_hmac('sha256', self::canonicalJson($data), $key);
    }

    /**
     * Returns the keys of a key option, after checking them.
     *
     * @param string|array $signingKey A key, or a list of keys.
     *
     * @return string[] The keys, at least one.
     *
     * @throws InvalidConfigException If there is no key, or a key is shorter than 32 bytes or not a string.
     */
    private static function signingKeys(string|array $signingKey): array {
        $keys = is_string($signingKey) ? [$signingKey] : array_values($signingKey);
        $valid = count($keys) > 0;

        foreach ($keys as $key) {
            $valid = $valid && is_string($key) && strlen($key) >= self::MIN_KEY_LENGTH;
        }

        if (!$valid) {
            throw new InvalidConfigException(
                'A resume signing key must be a string of at least '.self::MIN_KEY_LENGTH.' bytes, or a non-empty list of them.',
                ChatOption::RESUME_SIGNING_KEY
            );
        }

        return $keys;
    }

    /**
     * Sorts the keys of every object in the data, keeping the order of lists.
     *
     * @param mixed $value The data.
     *
     * @return mixed The sorted data.
     */
    private static function sortKeys(mixed $value): mixed {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($item) => self::sortKeys($item), $value);
    }

    /**
     * Reads the time the run worked from the array form.
     *
     * The field is optional, so a state written before it existed reads as 0.
     *
     * @param array<string, mixed> $data The data.
     *
     * @return float The seconds.
     *
     * @throws ResumeStateException If the field is there but is not a non-negative finite number.
     */
    private static function timeUsedFrom(array $data): float {
        if (!array_key_exists('time_used', $data)) {
            return 0.0;
        }

        $value = $data['time_used'];

        if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value < 0) {
            throw new ResumeStateException(ResumeStateException::REASON_INVALID_FORMAT, "The paused run has no valid 'time_used'.");
        }

        return (float) $value;
    }

    /**
     * Checks that the signature of the data matches one of the keys.
     *
     * @param array<string, mixed> $data The data.
     * @param string[] $keys The keys.
     *
     * @throws ResumeStateException If the data has no signature, or it matches no key.
     */
    private static function verifySignature(array $data, array $keys): void {
        if (!array_key_exists('signature', $data)) {
            throw new ResumeStateException(
                ResumeStateException::REASON_MISSING_SIGNATURE,
                'The paused run has no signature, but a signing key was given.'
            );
        }

        foreach ($keys as $key) {
            if (is_string($data['signature']) && hash_equals(self::sign($data, $key), $data['signature'])) {
                return;
            }
        }

        throw new ResumeStateException(
            ResumeStateException::REASON_BAD_SIGNATURE,
            'The signature of the paused run matches no signing key: the state was changed, or signed with another key.'
        );
    }
}
