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

/**
 * What the time budget of a run covers (ChatOption::RUN_TIME_LIMIT, ADR-0067).
 *
 * Suspend and resume (ADR-0066) lets one run span several calls. The scope says
 * whether each call has its own budget or the whole run shares one.
 *
 * @author Ibrahim
 */
enum RunTimeScope: string {
    /**
     * One call. A resuming call starts a new clock from its own limit, and the
     * time the user spent answering never counts. This is the default, and it
     * matches a host's limit, which is also per request.
     */
    case CALL = 'call';

    /**
     * The working time of the whole run. A resume continues with the limit minus
     * the time the run worked before it paused.
     */
    case RUN = 'run';
}
