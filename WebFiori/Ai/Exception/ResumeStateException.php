<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai\Exception;

/**
 * Thrown when a paused run cannot be resumed from the given state.
 *
 * All checks run before any request is sent, so a rejected state costs nothing.
 * {@see getReason()} names the check that failed. See ADR-0066.
 *
 * @author Ibrahim
 */
class ResumeStateException extends AiException {
    /**
     * The signature of the state does not match any of the signing keys.
     */
    public const REASON_BAD_SIGNATURE = 'bad_signature';
    /**
     * The state is older than the allowed age, or claims to be from the future.
     */
    public const REASON_EXPIRED = 'expired';
    /**
     * The state is not a paused run in a readable form.
     */
    public const REASON_INVALID_FORMAT = 'invalid_format';
    /**
     * A pending question has no answer.
     */
    public const REASON_MISSING_ANSWER = 'missing_answer';
    /**
     * A signing key was given, but the state has no signature.
     */
    public const REASON_MISSING_SIGNATURE = 'missing_signature';
    /**
     * A tool that asked a question is not among the tools of the resuming call.
     */
    public const REASON_TOOL_NOT_AVAILABLE = 'tool_not_available';
    /**
     * An answer is for a tool call that asked nothing.
     */
    public const REASON_UNKNOWN_ANSWER = 'unknown_answer';
    /**
     * The state was written by a format version this library cannot read.
     */
    public const REASON_UNSUPPORTED_VERSION = 'unsupported_version';

    /**
     * The check that failed: one of the REASON_* constants.
     *
     * @var string
     */
    private string $reason;

    /**
     * Creates a new ResumeStateException instance.
     *
     * @param string $reason One of the REASON_* constants.
     * @param string $message A description of the problem.
     */
    public function __construct(string $reason, string $message) {
        parent::__construct($message);
        $this->reason = $reason;
    }

    /**
     * Returns the check that failed.
     *
     * @return string One of the REASON_* constants.
     */
    public function getReason(): string {
        return $this->reason;
    }
}
