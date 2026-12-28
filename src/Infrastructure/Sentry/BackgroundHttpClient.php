<?php

declare(strict_types=1);

namespace App\Infrastructure\Sentry;

use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Options;
use Swoole\Coroutine;

/**
 * Sends to Sentry from separate coroutines, so no request ever waits for Sentry.
 *
 * The SDK sends synchronously, and MetricsRecorder flushes after every single metric: each request made
 * four calls to Sentry before its response went out. With Sentry unreachable, each call waited for its
 * full timeout while holding one of the worker's max_concurrency turns, which stalled the whole site.
 *
 * Both the backlog and the number of concurrent calls are bounded. What does not fit is dropped: losing
 * telemetry during a Sentry outage is fine, running out of memory is not.
 */
final class BackgroundHttpClient implements HttpClientInterface
{
    /** @var \SplQueue<array{Request, Options}> */
    private readonly \SplQueue $pending;

    private int $senders = 0;

    private ?Response $rateLimit = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly int $maxPending = 200,
        private readonly int $maxSenders = 10,
    ) {
        /** @var \SplQueue<array{Request, Options}> $pending */
        $pending = new \SplQueue();
        $this->pending = $pending;
    }

    #[\Override]
    public function sendRequest(Request $request, Options $options): Response
    {
        // Console commands and shutdown functions (fatal errors) may end before a coroutine gets to run.
        /** @var int $coroutineId */
        $coroutineId = Coroutine::getCid();
        if ($coroutineId < 0) {
            return $this->httpClient->sendRequest($request, $options);
        }

        if ($this->pending->count() >= $this->maxPending) {
            // Status 0 means "no response" to the SDK, which counts the event as discarded.
            return new Response(0, [], 'Dropped: too many events are already waiting to be sent.');
        }

        $this->pending->enqueue([$request, $options]);
        $this->startSender();

        // The SDK learns about rate limits from responses, so it gets the last one it has not seen yet.
        $rateLimit = $this->rateLimit;
        $this->rateLimit = null;

        return $rateLimit ?? new Response(202, [], '');
    }

    private function startSender(): void
    {
        if ($this->senders >= $this->maxSenders) {
            return;
        }

        ++$this->senders;
        if (Coroutine::create($this->sendPending(...)) === false) {
            --$this->senders;
        }
    }

    private function sendPending(): void
    {
        try {
            while (!$this->pending->isEmpty()) {
                $this->deliver(...$this->pending->dequeue());
            }
        } finally {
            --$this->senders;
        }
    }

    private function deliver(Request $request, Options $options): void
    {
        try {
            $response = $this->httpClient->sendRequest($request, $options);
        } catch (\Throwable) {
            // Nobody is waiting for this result, and an exception leaving a coroutine kills the worker.
            return;
        }

        if (
            $response->getStatusCode() === 429
            || $response->hasHeader('X-Sentry-Rate-Limits')
            || $response->hasHeader('Retry-After')
        ) {
            $this->rateLimit = $response;
        }
    }
}
