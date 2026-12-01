<?php

declare(strict_types=1);

namespace Manza\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Manza\Client;
use Manza\Exception\ApiException;
use Manza\Page;
use PHPUnit\Framework\TestCase;

/**
 * Mirror of manza-ruby's spec/manza/resources/webhook_deliveries_spec.rb.
 *
 * The seed sends a test ping to MANZA_FIXTURE_WEBHOOK_ID (an example.com URL)
 * and keeps its delivery id. A delivery fails only after its last retry,
 * about 28h later, so at record time it is pending or succeeded: the retry
 * cassette records the refusal, not the 202.
 */
final class WebhookDeliveriesTest extends TestCase
{
    private function replayClient(string ...$cassettes): Client
    {
        return new Client(
            apiKey: 'test-api-key-for-replay',
            baseUrl: 'https://ma.manza.dev',
            httpClient: CassetteReplayHandler::client(...$cassettes),
        );
    }

    public function testListReturnsAPageOfTheEndpointsDeliveries(): void
    {
        $client = $this->replayClient('webhook_deliveries/list');

        $page = $client->webhookDeliveries->list(FixtureIds::id('MANZA_FIXTURE_WEBHOOK_ID'), limit: 10);

        $this->assertInstanceOf(Page::class, $page);
        $matches = array_values(array_filter(
            $page->data,
            static fn (array $d): bool => ($d['id'] ?? null) === FixtureIds::id('MANZA_FIXTURE_WEBHOOK_DELIVERY_ID'),
        ));
        $this->assertCount(1, $matches);
        $delivery = $matches[0];
        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_WEBHOOK_ID'), $delivery['endpoint_id'] ?? null);
        $this->assertIsString($delivery['event_type'] ?? null);
        $this->assertIsString($delivery['status'] ?? null);
        $this->assertIsInt($delivery['attempts'] ?? null);
        $this->assertIsInt($delivery['max_attempts'] ?? null);
        $this->assertArrayNotHasKey('payload', $delivery);
    }

    public function testListWithAnUnknownStatusIsAValidationErrorWithParamStatus(): void
    {
        $client = $this->replayClient('webhook_deliveries/list_invalid_status');

        try {
            $client->webhookDeliveries->list(FixtureIds::id('MANZA_FIXTURE_WEBHOOK_ID'), status: 'bounced');
            $this->fail('expected a validation ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->status);
            $this->assertSame('validation', $e->kind);
            $this->assertSame('status', $e->param);
        }
    }

    public function testGetReturnsTheDeliveryWithItsPayloadAndResponseBody(): void
    {
        $client = $this->replayClient('webhook_deliveries/get');

        $resp = $client->webhookDeliveries->get(FixtureIds::id('MANZA_FIXTURE_WEBHOOK_DELIVERY_ID'));

        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_WEBHOOK_DELIVERY_ID'), $resp->body['id'] ?? null);
        $this->assertIsArray($resp->body['payload'] ?? null);
        $this->assertArrayHasKey('response_body', $resp->body);
    }

    public function testRetryOnADeliveryThatHasNotFailedIsAStateError(): void
    {
        $client = $this->replayClient('webhook_deliveries/retry_not_failed');

        try {
            $client->webhookDeliveries->retry(FixtureIds::id('MANZA_FIXTURE_WEBHOOK_DELIVERY_ID'));
            $this->fail('expected a validation ApiException');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('validation', $e->kind);
            $this->assertSame('state_error', $e->type);
            $this->assertSame('Only failed deliveries can be retried', $e->getMessage());
        }
    }

    /**
     * A failed delivery cannot be recorded (see above); the request shape and
     * the 202 body follow getmanza/app spec/requests/api/webhook_deliveries_spec.rb.
     */
    public function testRetryPostsToTheDeliverysRetryPathAndReturnsTheQueuedAnswer(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Psr7Response(202, ['Content-Type' => 'application/json'], '{"delivery_id":"dlv 1","status":"queued"}'),
        ]));
        $stack->push(Middleware::history($history));
        $client = new Client(apiKey: 'k', baseUrl: 'https://staging.manza.example', httpClient: new GuzzleClient(['handler' => $stack]));

        $resp = $client->webhookDeliveries->retry('dlv 1');

        $this->assertSame('POST', $history[0]['request']->getMethod());
        $this->assertSame('https://staging.manza.example/api/webhook_deliveries/dlv%201/retry', (string) $history[0]['request']->getUri());
        $this->assertSame(202, $resp->status);
        $this->assertSame(['delivery_id' => 'dlv 1', 'status' => 'queued'], $resp->body);
    }
}
