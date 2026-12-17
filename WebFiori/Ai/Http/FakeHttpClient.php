<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Ai\Http;

use WebFiori\Ai\Exception\HttpErrorResponseException;

use WebFiori\Ai\Exception\OperationCancelledException;

/**
 * A fake HTTP client for use in unit and integration tests.
 *
 * This client records all requests made and returns pre-configured
 * responses without making actual network calls.
 *
 * @author Ibrahim
 */
class FakeHttpClient implements HttpClientInterface {
    /**
     * All requests that have been sent through this client.
     *
     * @var HttpRequest[]
     */
    private array $requests = [];

    /**
     * Queue of responses to return for successive calls.
     *
     * @var array<HttpResponse|\Throwable>
     */
    private array $responseQueue = [];

    /**
     * Queue of streaming chunks to emit for successive streaming calls.
     *
     * Each entry is a list of chunks, or an error response that
     * {@see sendStreaming()} throws as an {@see HttpErrorResponseException}.
     *
     * @var array<int, string[]|HttpResponse>
     */
    private array $streamingQueue = [];

    /**
     * Adds an exception to the queue.
     *
     * When this entry is dequeued, the exception is thrown instead of
     * returning a response. Useful for testing retry and error handling logic.
     *
     * @param \Throwable $exception The exception to throw.
     *
     * @return self Returns the instance for method chaining.
     */
    public function addException(\Throwable $exception): self {
        $this->responseQueue[] = $exception;

        return $this;
    }

    /**
     * Adds a response to the queue.
     *
     * Responses are returned in FIFO order. Each call to {@see send()}
     * consumes one response from the queue.
     *
     * @param HttpResponse $response The response to enqueue.
     *
     * @return self Returns the instance for method chaining.
     */
    public function addResponse(HttpResponse $response): self {
        $this->responseQueue[] = $response;

        return $this;
    }

    /**
     * Adds streaming chunks to the queue.
     *
     * Chunks are emitted in order for the next call to {@see sendStreaming()}.
     *
     * @param string[] $chunks The chunks to emit.
     *
     * @return self Returns the instance for method chaining.
     */
    public function addStreamingChunks(array $chunks): self {
        $this->streamingQueue[] = $chunks;

        return $this;
    }

    /**
     * Adds an error response to the streaming queue.
     *
     * The next call to {@see sendStreaming()} that reaches this entry emits no
     * chunks and throws an {@see HttpErrorResponseException} with the response,
     * as {@see CurlHttpClient} does when a server answers a streaming request
     * with an error status.
     *
     * @param HttpResponse $response The error response (status 400 or higher).
     *
     * @return self Returns the instance for method chaining.
     */
    public function addStreamingErrorResponse(HttpResponse $response): self {
        $this->streamingQueue[] = $response;

        return $this;
    }

    /**
     * Returns the last request that was sent.
     *
     * @return HttpRequest|null The last request, or null if no requests were made.
     */
    public function getLastRequest(): ?HttpRequest {
        if (empty($this->requests)) {
            return null;
        }

        return $this->requests[count($this->requests) - 1];
    }

    /**
     * Returns all requests that have been sent through this client.
     *
     * @return HttpRequest[] An array of all recorded requests.
     */
    public function getRequests(): array {
        return $this->requests;
    }

    /**
     * Resets the client state, clearing all recorded requests and queued responses.
     *
     * @return self Returns the instance for method chaining.
     */
    public function reset(): self {
        $this->requests = [];
        $this->responseQueue = [];
        $this->streamingQueue = [];

        return $this;
    }

    /**
     * Records the request and returns the next response from the queue.
     *
     * If the next queued item is a Throwable (added via {@see addException()}),
     * it is thrown instead of returning a response.
     *
     * @param HttpRequest $request The request to send.
     *
     * @return HttpResponse The next queued response.
     *
     * @throws \Throwable If the next queued item is an exception.
     * @throws \RuntimeException If no responses are queued.
     */
    public function send(HttpRequest $request): HttpResponse {
        $this->requests[] = $request;

        // Mirror CurlHttpClient::send(): a cancelled token aborts the transfer
        // and surfaces as OperationCancelledException.
        $token = $request->getCancellationToken();

        if ($token !== null && $token->isCancelled()) {
            throw new OperationCancelledException();
        }

        if (empty($this->responseQueue)) {
            throw new \RuntimeException(
                'FakeHttpClient: No responses queued. Call addResponse() before sending requests.'
            );
        }

        $next = array_shift($this->responseQueue);

        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    /**
     * Records the request and emits chunks from the streaming queue.
     *
     * @param HttpRequest $request The request to send.
     * @param callable $onChunk Callback invoked for each chunk of data.
     *        The callback signature is: function(string $chunk): void
     *
     * @throws \RuntimeException If no streaming chunks are queued.
     */
    public function sendStreaming(HttpRequest $request, callable $onChunk): void {
        $this->requests[] = $request;

        if (empty($this->streamingQueue)) {
            throw new \RuntimeException(
                'FakeHttpClient: No streaming chunks queued. Call addStreamingChunks() before streaming.'
            );
        }

        $chunks = array_shift($this->streamingQueue);

        if ($chunks instanceof HttpResponse) {
            throw new HttpErrorResponseException($chunks);
        }
        $token = $request->getCancellationToken();

        foreach ($chunks as $chunk) {
            // Mirror CurlHttpClient: abort before emitting further chunks once
            // the request has been cancelled.
            if ($token !== null && $token->isCancelled()) {
                throw new OperationCancelledException();
            }

            $onChunk($chunk);
        }

        // A cancel that lands after the last chunk (or before any) must still
        // surface as a cancellation rather than a normal completion.
        if ($token !== null && $token->isCancelled()) {
            throw new OperationCancelledException();
        }
    }
}
