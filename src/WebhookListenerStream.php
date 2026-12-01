<?php

declare(strict_types=1);

namespace Manza;

use Manza\Exception\ApiException;
use Manza\Exception\ConnectionException;
use GuzzleHttp\Psr7\Utils;
use Manza\Internal\SseFrameParser;
use Psr\Http\Message\ResponseInterface;

/**
 * Reads a listen session's server-sent event stream (beta). Built by
 * {@see Resources\WebhookListeners::stream()}; see there for the contract.
 *
 * @internal
 */
final class WebhookListenerStream
{
    /**
     * Reconnect backoff: doubles from BACKOFF_INITIAL up to BACKOFF_MAX
     * (seconds), and resets after a connection delivered a webhook or stayed
     * up for BACKOFF_MAX.
     */
    public const BACKOFF_INITIAL = 0.5;
    public const BACKOFF_MAX = 10.0;

    /**
     * The server sends a heartbeat comment every 15 seconds: a connection
     * silent for this long is dead, and is reopened with Last-Event-ID.
     */
    public const READ_TIMEOUT = 60.0;

    private const CHUNK_SIZE = 8192;

    private ?string $lastId;

    /** @var \Closure(float): void */
    private readonly \Closure $sleep;

    /**
     * @param \Closure(float): void|null $sleep Waits between reconnects (seconds); for tests
     */
    public function __construct(
        private readonly Client $client,
        private readonly string $streamUrl,
        ?string $lastEventId = null,
        ?\Closure $sleep = null,
    ) {
        $this->lastId = $lastEventId;
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    /**
     * Yields ListenerEvent and ListenerClosed values until the stream ends;
     * returns the ListenerClosed (`$generator->getReturn()`).
     *
     * @return \Generator<int, ListenerEvent|ListenerClosed, mixed, ListenerClosed>
     *
     * @throws ApiException
     * @throws ConnectionException
     * @throws \InvalidArgumentException
     */
    public function events(): \Generator
    {
        $path = $this->targetPath();
        $backoff = self::BACKOFF_INITIAL;
        $opened = false;

        while (true) {
            $wait = $backoff;
            try {
                $response = $this->connect($path);
                $opened = true;
                $connectedAt = hrtime(true) / 1e9;
                $delivered = false;
                $parser = new SseFrameParser($this->lastId);
                try {
                    foreach ($this->read($response, $parser) as $item) {
                        $delivered = $delivered || $item instanceof ListenerEvent;
                        yield $item;
                        if ($item instanceof ListenerClosed) {
                            return $item;
                        }
                    }
                } finally {
                    $this->lastId = $parser->lastId();
                    $response->getBody()->close();
                }

                // Only a healthy connection resets the backoff: one that opens
                // and drops at once is retried more slowly each time.
                if ($delivered || hrtime(true) / 1e9 - $connectedAt >= self::BACKOFF_MAX) {
                    $backoff = $wait = self::BACKOFF_INITIAL;
                }
            } catch (ConnectionException $e) {
                if (!$opened) {
                    throw $e;
                }
            } catch (ApiException $e) {
                if (!$opened || !\in_array($e->kind, ['rate_limit', 'server'], true)) {
                    throw $e;
                }
                if ($e->kind === 'rate_limit' && $e->retryAfter !== null && $e->retryAfter > 0) {
                    $wait = max($wait, (float) $e->retryAfter);
                }
            }

            ($this->sleep)($wait);
            $backoff = min($backoff * 2, self::BACKOFF_MAX);
        }
    }

    /**
     * One open connection's frames; ends when the connection drops (EOF, a
     * transport error, or READ_TIMEOUT without a byte).
     *
     * @return \Generator<int, ListenerEvent|ListenerClosed>
     */
    private function read(ResponseInterface $response, SseFrameParser $parser): \Generator
    {
        $body = $response->getBody();
        while (true) {
            try {
                $chunk = $body->read(self::CHUNK_SIZE);
            } catch (\RuntimeException) {
                return;
            }

            if ($chunk === '') {
                if ($body->eof() || $body->getMetadata('timed_out') === true) {
                    return;
                }

                continue;
            }

            yield from $parser->feed($chunk);
        }
    }

    /**
     * Opens one connection. A redirect is never followed (it could carry the
     * key elsewhere): a 3xx throws like any other refusal.
     *
     * @throws ApiException
     * @throws ConnectionException
     */
    private function connect(string $path): ResponseInterface
    {
        $response = $this->client->openEventStream($path, $this->lastId, self::READ_TIMEOUT);

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $contents = (string) $response->getBody();
            $response->getBody()->close();
            $decoded = $contents === '' ? null : json_decode($contents, true);

            throw ApiException::fromResponse($response, \is_array($decoded) ? $decoded : []);
        }

        $contentType = $response->getHeaderLine('Content-Type');
        $mediaType = strtolower(trim(explode(';', $contentType)[0]));
        if ($mediaType !== 'text/event-stream') {
            $response->getBody()->close();
            $requestId = $response->getHeaderLine('X-Request-Id');

            // Not a ConnectionException: a misrouted answer is not retried.
            throw new ApiException(
                status: $status,
                kind: 'api',
                type: null,
                message: sprintf('Stream answered %d with Content-Type "%s", not text/event-stream', $status, $contentType),
                param: null,
                requestId: $requestId !== '' ? $requestId : null,
                retryAfter: null,
                body: [],
            );
        }

        return self::unbuffered($response);
    }

    /**
     * A chunked body goes through PHP's de-chunking filter, which blocks a
     * read until it has filled the requested length: heartbeats and small
     * frames would wait for 8 KiB or the end of the connection. A chunk size
     * of 1 makes each read return what has arrived; a body that is not
     * chunked is still read straight from the socket in full reads.
     */
    private static function unbuffered(ResponseInterface $response): ResponseInterface
    {
        // A custom handler's body may hold no PHP stream: read it as it is.
        $meta = $response->getBody()->getMetadata();
        if (!\is_array($meta) || !isset($meta['stream_type'])) {
            return $response;
        }
        $resource = $response->getBody()->detach();
        if (!\is_resource($resource)) {
            return $response;
        }
        stream_set_chunk_size($resource, 1);

        return $response->withBody(Utils::streamFor($resource));
    }

    /**
     * The stream_url's path and query, read on the client's base URL. An
     * absolute stream_url's own scheme and host are ignored, so the API key
     * never leaves the API host: staging answers with a legacy host
     * (staging.zazu.ma) while clients talk to ma.manza.dev, the same app.
     *
     * @throws \InvalidArgumentException
     */
    private function targetPath(): string
    {
        if ($this->streamUrl === '') {
            throw new \InvalidArgumentException('webhook listener has no stream_url');
        }

        $parts = parse_url($this->streamUrl);
        if ($parts === false) {
            throw new \InvalidArgumentException('webhook listener stream_url is not a URL');
        }

        $path = ltrim($parts['path'] ?? '', '/');
        if ($path === '') {
            throw new \InvalidArgumentException('webhook listener stream_url has no path');
        }

        return isset($parts['query']) ? "{$path}?{$parts['query']}" : $path;
    }
}
