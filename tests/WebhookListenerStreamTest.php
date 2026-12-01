<?php

declare(strict_types=1);

namespace Manza\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\BufferStream;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Manza\Client;
use Manza\Exception\ApiException;
use Manza\Exception\ConnectionException;
use Manza\ListenerClosed;
use Manza\ListenerEvent;
use Manza\Tests\Support\SseStubServer;
use Manza\WebhookListenerStream;
use PHPUnit\Framework\TestCase;

/**
 * The listen stream against a real local socket (tests/Support/SseStubServer.php):
 * cassettes cannot hold server-sent events. Only create and close have
 * cassettes. Mirror of manza-ruby's spec/manza/webhook_listener_stream_spec.rb.
 */
final class WebhookListenerStreamTest extends TestCase
{
    private const TOKEN_PATH = '/api/webhook_listeners/stream/signed-token';
    private const BODY_JSON = '{"event":"payment_link.paid","event_id":"evt_1","data":{"id":"pl_1"}}';

    /** @var list<SseStubServer> */
    private array $servers = [];

    /** @var list<float> */
    private array $waits = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
    }

    /**
     * @param list<array{string, string|int}> ...$scripts
     */
    private function serve(array ...$scripts): SseStubServer
    {
        return $this->servers[] = new SseStubServer(...$scripts);
    }

    private function clientFor(SseStubServer $server, ?string $apiVersion = null): Client
    {
        return new Client(apiKey: 'sk_test_stream', baseUrl: $server->baseUrl(), apiVersion: $apiVersion);
    }

    /**
     * Records each backoff wait instead of sleeping; a stream that keeps
     * reconnecting past what a test scripted fails instead of looping.
     */
    private function streamFor(SseStubServer $server, string $url = self::TOKEN_PATH, ?string $lastEventId = null, ?Client $client = null): WebhookListenerStream
    {
        return new WebhookListenerStream(
            $client ?? $this->clientFor($server),
            $url,
            $lastEventId,
            function (float $seconds): void {
                $this->waits[] = $seconds;
                if (\count($this->waits) > 10) {
                    throw new \LogicException('the stream kept reconnecting');
                }
            },
        );
    }

    /**
     * @return array{id: string, event_type: string, event_id: string, body: string}
     */
    private static function webhookData(): array
    {
        return ['id' => 'dlv_1', 'event_type' => 'payment_link.paid', 'event_id' => 'evt_1', 'body' => self::BODY_JSON];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private static function webhookFrame(string $streamId, array $overrides = []): string
    {
        return SseStubServer::frame('webhook', array_merge(self::webhookData(), $overrides), $streamId);
    }

    private static function closedFrame(): string
    {
        return SseStubServer::frame('listener_closed', ['id' => 'whl_1', 'reason' => 'closed']);
    }

    /**
     * @return list<ListenerEvent|ListenerClosed>
     */
    private static function drain(WebhookListenerStream $stream): array
    {
        return iterator_to_array($stream->events(), false);
    }

    public function testYieldsWebhookFramesWithTheRawBodySkippingHeartbeatsAndOtherEvents(): void
    {
        $server = $this->serve(SseStubServer::stream(
            ": heartbeat\n\n",
            SseStubServer::frame('pgbus:connected', ['queue' => 'whl_x']),
            self::webhookFrame('41'),
            self::closedFrame(),
        ));

        $events = self::drain($this->streamFor($server));

        $this->assertEquals(new ListenerEvent('dlv_1', 'payment_link.paid', 'evt_1', self::BODY_JSON, '41'), $events[0]);
        $this->assertSame(self::BODY_JSON, $events[0]->body);
        $this->assertEquals(new ListenerClosed('whl_1', 'closed'), $events[1]);
        $this->assertCount(2, $events);
    }

    public function testSendsTheApiKeyAndAsksForAnEventStreamWithNoLastEventIdOnAFreshStart(): void
    {
        $server = $this->serve(SseStubServer::stream(self::closedFrame()));

        self::drain($this->streamFor($server, client: $this->clientFor($server, '2026-11-13')));

        $request = $server->requests()[0];
        $this->assertSame(self::TOKEN_PATH, $request['path']);
        $this->assertSame('Bearer sk_test_stream', $request['authorization']);
        $this->assertSame('text/event-stream', $request['accept']);
        $this->assertSame('2026-11-13', $request['manza-version']);
        $this->assertSame('identity', $request['accept-encoding']);
        $this->assertArrayNotHasKey('last-event-id', $request);
    }

    public function testResumesAfterAGivenLastEventId(): void
    {
        $server = $this->serve(SseStubServer::stream(self::closedFrame()));

        self::drain($this->streamFor($server, lastEventId: '17'));

        $this->assertSame('17', $server->requests()[0]['last-event-id']);
    }

    public function testYieldsEachFrameAsItArrivesBeforeTheConnectionEndsEvenWhenSplitAcrossWrites(): void
    {
        $frame = self::webhookFrame('1');
        // The server holds the closing frame back until the test has seen the webhook.
        $gate = sys_get_temp_dir() . '/manza-sse-gate-' . bin2hex(random_bytes(6));
        $server = $this->serve([
            ['write', SseStubServer::STREAM_HEADER],
            ['write', substr($frame, 0, 20)],
            ['sleep', 50],
            ['write', substr($frame, 20)],
            ['wait', $gate],
            ['write', self::closedFrame()],
        ]);

        $seen = [];
        try {
            foreach ($this->streamFor($server)->events() as $event) {
                $seen[] = $event::class;
                if ($event instanceof ListenerEvent) {
                    touch($gate);
                }
            }
        } finally {
            @unlink($gate);
        }

        $this->assertSame([ListenerEvent::class, ListenerClosed::class], $seen);
    }

    /**
     * A chunked body goes through PHP's de-chunking filter, which buffers a
     * large read until it fills: frames must still come out as they arrive.
     */
    public function testYieldsEachFrameAsItArrivesOnAChunkedStream(): void
    {
        $gate = sys_get_temp_dir() . '/manza-sse-gate-' . bin2hex(random_bytes(6));
        $server = $this->serve([
            ['write', SseStubServer::CHUNKED_STREAM_HEADER],
            ['write', SseStubServer::chunk(self::webhookFrame('1'))],
            ['wait', $gate],
            ['write', SseStubServer::chunk(": heartbeat\n\n")],
            ['write', SseStubServer::chunk(self::closedFrame())],
            ['write', SseStubServer::chunk('')],
        ]);

        $seen = [];
        try {
            foreach ($this->streamFor($server)->events() as $event) {
                $seen[] = $event::class;
                if ($event instanceof ListenerEvent) {
                    touch($gate);
                }
            }
        } finally {
            @unlink($gate);
        }

        $this->assertSame([ListenerEvent::class, ListenerClosed::class], $seen);
        $this->assertCount(1, $server->requests());
    }

    /** A large frame split over many chunks is reassembled byte for byte. */
    public function testReassemblesALargeFrameSplitAcrossChunks(): void
    {
        $body = json_encode(['event' => 'payment_link.paid', 'data' => ['note' => str_repeat('é', 15000)]], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        $frame = self::webhookFrame('7', ['body' => $body]);
        $steps = [['write', SseStubServer::CHUNKED_STREAM_HEADER]];
        foreach (str_split($frame, 4000) as $part) {
            $steps[] = ['write', SseStubServer::chunk($part)];
        }
        $steps[] = ['write', SseStubServer::chunk(self::closedFrame())];
        $steps[] = ['write', SseStubServer::chunk('')];
        $server = $this->serve($steps);

        $events = self::drain($this->streamFor($server));

        $this->assertSame($body, $events[0]->body);
        $this->assertEquals(new ListenerClosed('whl_1', 'closed'), $events[1]);
    }

    /** SSE allows CRLF and lone CR line endings, and one leading byte order mark. */
    public function testParsesCrlfAndCrLineEndingsAndALeadingBomEvenWhenSplitByteByByte(): void
    {
        $crlf = str_replace("\n", "\r\n", self::webhookFrame('1'));
        $cr = str_replace("\n", "\r", self::webhookFrame('2', ['id' => 'dlv_2']));
        $steps = [['write', SseStubServer::STREAM_HEADER]];
        foreach (str_split("\u{FEFF}" . $crlf . $cr) as $byte) {
            $steps[] = ['write', $byte];
        }
        $steps[] = ['write', self::closedFrame()];
        $server = $this->serve($steps);

        $events = self::drain($this->streamFor($server));

        $this->assertEquals(new ListenerEvent('dlv_1', 'payment_link.paid', 'evt_1', self::BODY_JSON, '1'), $events[0]);
        $this->assertEquals(new ListenerEvent('dlv_2', 'payment_link.paid', 'evt_1', self::BODY_JSON, '2'), $events[1]);
        $this->assertEquals(new ListenerClosed('whl_1', 'closed'), $events[2]);
        $this->assertCount(3, $events);
    }

    public function testReturnsTheListenerClosedFrameAndDoesNotReconnect(): void
    {
        $server = $this->serve(SseStubServer::stream(self::closedFrame()));

        $events = $this->streamFor($server)->events();
        iterator_to_array($events, false);

        $this->assertEquals(new ListenerClosed('whl_1', 'closed'), $events->getReturn());
        $this->assertCount(1, $server->requests());
    }

    public function testReconnectsAfterADropWithTheLastCompleteFramesIdReDeliveringAFrameCutOffMidWay(): void
    {
        $server = $this->serve(
            SseStubServer::stream(self::webhookFrame('1'), "id: 2\nevent: webhook\ndata: {\"id\":"),
            SseStubServer::stream(self::webhookFrame('2', ['id' => 'dlv_2']), self::closedFrame()),
        );

        $events = self::drain($this->streamFor($server));

        $ids = array_values(array_map(
            static fn (ListenerEvent $event): ?string => $event->streamId,
            array_filter($events, static fn (object $event): bool => $event instanceof ListenerEvent),
        ));
        $this->assertSame(['1', '2'], $ids);
        $this->assertSame([null, '1'], array_map(static fn (array $r): ?string => $r['last-event-id'] ?? null, $server->requests()));
        // The first connection delivered a webhook, so the backoff stays at its start.
        $this->assertSame([0.5], $this->waits);
    }

    public function testBacksOffDoublingThroughDropsA429sRetryAfterAndA5xxOnceTheStreamHasOpened(): void
    {
        $server = $this->serve(
            SseStubServer::stream(": heartbeat\n\n"),
            SseStubServer::stream(": heartbeat\n\n"),
            SseStubServer::status(429, ['error' => ['type' => 'rate_limit_error', 'message' => 'Slow down']], ['Retry-After' => '3']),
            SseStubServer::status(503, ['error' => ['message' => 'Unavailable']]),
            SseStubServer::stream(self::closedFrame()),
        );

        self::drain($this->streamFor($server));

        // A connection that drops at once, with no webhook, does not reset it.
        $this->assertSame([0.5, 1.0, 3.0, 4.0], $this->waits);
        $this->assertCount(5, $server->requests());
    }

    public function testThrowsTheMappedErrorWhenTheFirstConnectIsRefusedWithoutRetrying(): void
    {
        $server = $this->serve(SseStubServer::status(403, ['error' => ['type' => 'forbidden_error', 'message' => 'Stream refused']]));

        try {
            self::drain($this->streamFor($server));
            $this->fail('expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->status);
            $this->assertSame('forbidden', $e->kind);
            $this->assertSame('Stream refused', $e->getMessage());
        }
        $this->assertCount(1, $server->requests());
    }

    public function testThrowsTheMappedErrorWhenAReconnectIsRefused(): void
    {
        $server = $this->serve(
            SseStubServer::stream(self::webhookFrame('1')),
            SseStubServer::status(404, ['error' => ['type' => 'not_found_error', 'message' => 'Not found']]),
        );

        try {
            self::drain($this->streamFor($server));
            $this->fail('expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame('not_found', $e->kind);
        }
    }

    public function testThrowsConnectionExceptionWhenTheFirstConnectFails(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($probe);
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        $client = new Client(apiKey: 'sk_test_stream', baseUrl: "http://{$address}");

        $this->expectException(ConnectionException::class);
        iterator_to_array((new WebhookListenerStream($client, self::TOKEN_PATH))->events(), false);
    }

    /** A drop before any answer is a failed first connect: never re-sent on its own. */
    public function testNeverReSendsTheRequestOnItsOwn(): void
    {
        $server = $this->serve([], []);

        try {
            self::drain($this->streamFor($server));
            $this->fail('expected ConnectionException');
        } catch (ConnectionException) {
            $this->assertCount(1, $server->requests());
        }
    }

    public function testRefusesA2xxThatIsNotAnEventStreamWithoutRetrying(): void
    {
        $server = $this->serve(SseStubServer::status(200, ['ok' => true]));

        try {
            self::drain($this->streamFor($server));
            $this->fail('expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame('api', $e->kind);
            $this->assertSame(200, $e->status);
            $this->assertStringContainsString('not text/event-stream', $e->getMessage());
        }
        $this->assertCount(1, $server->requests());
    }

    public function testNeverFollowsARedirect(): void
    {
        $server = $this->serve(SseStubServer::status(302, headers: ['Location' => 'https://elsewhere.example/stream']));

        try {
            self::drain($this->streamFor($server));
            $this->fail('expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(302, $e->status);
            $this->assertSame('api', $e->kind);
        }
        $this->assertCount(1, $server->requests());
    }

    public function testThrowsOnAWebhookFrameWithoutABody(): void
    {
        $data = self::webhookData();
        unset($data['body']);
        $server = $this->serve(SseStubServer::stream(SseStubServer::frame('webhook', $data, '9')));

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('malformed webhook frame "9"');
        self::drain($this->streamFor($server));
    }

    public function testAcceptsAnAbsoluteStreamUrlOnTheApiHost(): void
    {
        $server = $this->serve(SseStubServer::stream(self::closedFrame()));

        self::drain($this->streamFor($server, $server->baseUrl() . self::TOKEN_PATH));

        $this->assertSame(self::TOKEN_PATH, $server->requests()[0]['path']);
    }

    public function testThrowsOnAWebhookFrameWithAnEmptyBody(): void
    {
        $server = $this->serve(SseStubServer::stream(SseStubServer::frame('webhook', array_merge(self::webhookData(), ['body' => '']), '9')));

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('malformed webhook frame "9"');
        self::drain($this->streamFor($server));
    }

    public function testThrowsOnAListenerClosedFrameWhoseDataIsNotJson(): void
    {
        $server = $this->serve(SseStubServer::stream(SseStubServer::frame('listener_closed', 'not json')));

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('malformed frame');
        self::drain($this->streamFor($server));
    }

    public function testRefusesAStreamUrlWithOnlyAQuery(): void
    {
        $server = $this->serve();

        foreach (['https://elsewhere.example?token=1', '?token=1'] as $url) {
            try {
                self::drain($this->streamFor($server, $url));
                $this->fail("expected InvalidArgumentException for {$url}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $server->requests());
    }

    /** An absolute stream_url on another host: the key goes only to the API host. */
    public function testReadsAnAbsoluteStreamUrlsPathOnTheApiHostNeverSendingTheKeyToItsHost(): void
    {
        $server = $this->serve(SseStubServer::stream(self::closedFrame()));

        self::drain($this->streamFor($server, 'https://elsewhere.example' . self::TOKEN_PATH . '?resume=1'));

        $request = $server->requests()[0];
        $this->assertSame(self::TOKEN_PATH . '?resume=1', $request['path']);
        $this->assertSame('Bearer sk_test_stream', $request['authorization']);
        $this->assertSame(parse_url($server->baseUrl(), \PHP_URL_HOST) . ':' . parse_url($server->baseUrl(), \PHP_URL_PORT), $request['host']);
    }

    public function testRefusesAStreamUrlWithoutAPath(): void
    {
        $server = $this->serve();

        $this->expectException(\InvalidArgumentException::class);
        try {
            self::drain($this->streamFor($server, 'https://elsewhere.example'));
        } finally {
            $this->assertSame([], $server->requests());
        }
    }

    public function testRefusesABlankStreamUrl(): void
    {
        $server = $this->serve();

        $this->expectException(\InvalidArgumentException::class);
        self::drain($this->streamFor($server, ''));
    }

    /**
     * Without allow_url_fopen Guzzle's default client has only curl, which
     * buffers the whole body: the stream would hang silently. allow_url_fopen
     * cannot change at runtime, so this runs in a child process.
     */
    public function testRefusesToStreamOnTheDefaultClientWithoutAllowUrlFopen(): void
    {
        $code = sprintf(
            'require %s; try { iterator_to_array((new Manza\\Client(apiKey: "k", baseUrl: "http://127.0.0.1:1"))'
            . '->webhookListeners->stream("/api/webhook_listeners/stream/t"), false); echo "no exception"; }'
            . ' catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(); }',
            var_export(\dirname(__DIR__) . '/vendor/autoload.php', true),
        );
        $output = shell_exec(escapeshellarg(\PHP_BINARY) . ' -d allow_url_fopen=0 -r ' . escapeshellarg($code));

        $this->assertIsString($output);
        $this->assertStringStartsWith('Manza\\Exception\\ConfigurationException: ', $output);
        $this->assertStringContainsString('allow_url_fopen', $output);
    }

    /** A custom handler's body that holds no PHP stream is read as it is, never detached. */
    public function testReadsABodyThatIsNotResourceBackedFromACustomHandler(): void
    {
        $body = new BufferStream();
        $body->write(self::webhookFrame('1') . self::closedFrame());
        $http = new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([
            new Psr7Response(200, ['Content-Type' => 'text/event-stream'], $body),
        ]))]);
        $client = new Client(apiKey: 'k', baseUrl: 'https://ma.manza.dev', httpClient: $http);

        $events = self::drain(new WebhookListenerStream($client, self::TOKEN_PATH, sleep: function (): void {
            throw new \LogicException('the stream reconnected');
        }));

        $this->assertSame('dlv_1', $events[0]->id);
        $this->assertEquals(new ListenerClosed('whl_1', 'closed'), $events[1]);
    }

    public function testLetsAnExceptionFromTheConsumerPropagateAsItIsWithoutReconnecting(): void
    {
        $server = $this->serve(SseStubServer::stream(self::webhookFrame('1')));

        try {
            foreach ($this->streamFor($server)->events() as $event) {
                throw new \RuntimeException('local forward failed');
            }
            $this->fail('expected the consumer exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('local forward failed', $e->getMessage());
        }
        $this->assertCount(1, $server->requests());
    }

    public function testIsLazyAndYieldsTheFirstFrameWithoutReadingTheRest(): void
    {
        $server = $this->serve(SseStubServer::stream(self::webhookFrame('1'), self::closedFrame()));

        $events = $this->streamFor($server)->events();
        usleep(50_000);
        $this->assertSame([], $server->requests(), 'nothing is sent before iterating');

        $this->assertSame('dlv_1', $events->current()->id);
    }
}
