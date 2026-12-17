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

use WebFiori\Ai\Http\HttpResponse;

/**
 * Thrown by an HTTP client when the server answers a streaming request with an
 * error status (400 or higher).
 *
 * A streaming request hands the body to a callback as it arrives, so an error
 * body cannot be returned like the response of a normal request. The client
 * keeps the whole error response and throws it in this exception instead, and
 * `AbstractClient::streamChat()` maps it with the provider's error handling, as
 * `chat()` does for a normal response.
 *
 * @author Ibrahim
 */
class HttpErrorResponseException extends AiException {
    /**
     * The error response.
     *
     * @var HttpResponse
     */
    private HttpResponse $response;

    /**
     * Creates a new HttpErrorResponseException instance.
     *
     * @param HttpResponse $response The error response, with its status, headers and body.
     */
    public function __construct(HttpResponse $response) {
        parent::__construct('HTTP '.$response->getStatusCode().' error response to a streaming request.', $response->getStatusCode());
        $this->response = $response;
    }

    /**
     * Returns the error response.
     *
     * @return HttpResponse The response, with its status, headers and body.
     */
    public function getResponse(): HttpResponse {
        return $this->response;
    }
}
