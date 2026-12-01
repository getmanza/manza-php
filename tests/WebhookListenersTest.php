<?php

declare(strict_types=1);

namespace Manza\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Manza\Client;
use Manza\ListenerClosed;
use Manza\Resources\WebhookListeners;
use Manza\Response;
use Manza\Tests\Support\SseStubServer;
use PHPUnit\Framework\TestCase;

/**
 * Listen sessions (beta). Mirror of manza-ruby's
 * spec/manza/resources/webhook_listeners_spec.rb. There is no list endpoint,
 * so every recorded example that opens a session closes it in the same
 * cassette. The stream itself is tested against a local socket in
 * WebhookListenerStreamTest.
 */
final class WebhookListenersTest extends TestCase
{
    private function replayClient(string ...$cassettes): Client
    {
        return new Client(
            apiKey: 'test-api-key-for-replay',
            baseUrl: 'https://ma.manza.dev',
            httpClient: CassetteReplayHandler::client(...$cassettes),
        );
    }

    public function testCreateOpensAListenSessionWithAStreamUrlAndTheKeysListenSecret(): void
    {
        $client = $this->replayClient('webhook_listeners/create');

        $resp = $client->webhookListeners->create(events: ['payment_link.paid'], authorizer: false);
        try {
            $this->assertSame(201, $resp->status);
            $this->assertIsString($resp->body['id'] ?? null);
            $this->assertSame(['payment_link.paid'], $resp->body['events'] ?? null);
            $this->assertFalse($resp->body['authorizer'] ?? null);
            $this->assertIsString($resp->body['expires_at'] ?? null);
            $this->assertIsString($resp->body['signing_secret'] ?? null);
            $this->assertMatchesRegularExpression('#/api/webhook_listeners/stream/.+\z#', (string) ($resp->body['stream_url'] ?? ''));
        } finally {
            $client->webhookListeners->close($resp->body['id']);
        }
    }

    public function testCloseClosesTheSession(): void
    {
        $client = $this->replayClient('webhook_listeners/close');

        $id = $client->webhookListeners->create()->body['id'];
        $closed = $client->webhookListeners->close($id);

        $this->assertSame(204, $closed->status);
    }

    public function testCreateSendsAnEmptyEventsListEveryEventAndAuthorizerFalseByDefault(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Psr7Response(201, ['Content-Type' => 'application/json'], '{}')]));
        $stack->push(Middleware::history($history));
        $client = new Client(apiKey: 'k', baseUrl: 'https://staging.manza.example', httpClient: new GuzzleClient(['handler' => $stack]));

        $client->webhookListeners->create();

        $this->assertSame('https://staging.manza.example/api/webhook_listeners', (string) $history[0]['request']->getUri());
        $this->assertSame('{"events":[],"authorizer":false}', (string) $history[0]['request']->getBody());
    }

    public function testCreateSendsEventsAsAJsonList(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Psr7Response(201, ['Content-Type' => 'application/json'], '{}')]));
        $stack->push(Middleware::history($history));
        $client = new Client(apiKey: 'k', baseUrl: 'https://staging.manza.example', httpClient: new GuzzleClient(['handler' => $stack]));

        $client->webhookListeners->create(events: [3 => 'payment_link.paid'], authorizer: true);

        $this->assertSame('{"events":["payment_link.paid"],"authorizer":true}', (string) $history[0]['request']->getBody());
    }

    public function testScopeIsTheListenScope(): void
    {
        $this->assertSame('webhook_listeners:write', WebhookListeners::SCOPE);
    }

    public function testStreamReadsTheStreamUrlOfTheCreateResponseAsAnArrayAResponseOrTheUrlItself(): void
    {
        $closedFrame = SseStubServer::frame('listener_closed', ['id' => 'whl_1', 'reason' => 'revoked']);
        $server = new SseStubServer(...array_fill(0, 3, SseStubServer::stream($closedFrame)));
        try {
            $client = new Client(apiKey: 'sk_test_stream', baseUrl: $server->baseUrl());
            $path = '/api/webhook_listeners/stream/signed-token';
            $response = new Response(status: 201, requestId: null, body: ['stream_url' => $path], raw: '');

            $results = [];
            foreach ([['stream_url' => $path], $response, $path] as $listener) {
                $events = $client->webhookListeners->stream($listener);
                iterator_to_array($events, false);
                $results[] = $events->getReturn();
            }

            $this->assertEquals(array_fill(0, 3, new ListenerClosed('whl_1', 'revoked')), $results);
            $this->assertSame([$path, $path, $path], array_column($server->requests(), 'path'));
        } finally {
            $server->stop();
        }
    }

    public function testStreamWithoutAStreamUrlIsAnInvalidArgument(): void
    {
        $client = new Client(apiKey: 'k', baseUrl: 'http://127.0.0.1:1');

        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array($client->webhookListeners->stream(['id' => 'whl_1']), false);
    }
}
