<?php

declare(strict_types=1);

namespace Manza\Tests;

use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\TestCase;
use Manza\Client;
use Manza\Exception\ApiException;
use Manza\Page;
use Manza\TransferAuthorization;

/**
 * Mirror of manza-ruby's spec/manza/resources/*_spec.rb (and manza-go's
 * resources_test.go) — same cassettes, same assertions, per the
 * cross-language SDK contract.
 */
final class ResourcesTest extends TestCase
{
    private const REPLAY_BASE_URL = 'https://ma.manza.dev';

    private function replayClient(string ...$cassettes): Client
    {
        return $this->clientWith(CassetteReplayHandler::client(...$cassettes));
    }

    /** For the authorize cassettes: bodies match with `signature` removed. */
    private function signatureReplayClient(string $cassette): Client
    {
        return $this->clientWith(CassetteReplayHandler::clientIgnoringSignature($cassette));
    }

    private function clientWith(GuzzleClient $http): Client
    {
        return new Client(
            apiKey: 'test-api-key-for-replay',
            baseUrl: self::REPLAY_BASE_URL,
            httpClient: $http,
        );
    }

    public function testEntityGet(): void
    {
        $client = $this->replayClient('entity/get');

        $resp = $client->entity->get();

        $this->assertIsString($resp->body['id'] ?? null, 'expected string id');
    }

    public function testAccounts(): void
    {
        $client = $this->replayClient(
            'accounts/list',
            'accounts/get',
            'accounts/list_transactions',
            'accounts/get_transaction',
        );

        $page = $client->accounts->list();
        $this->assertNotEmpty($page->data, 'expected data rows');

        $accountId = FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID');
        $client->accounts->get($accountId);

        $client->accounts->listTransactions($accountId);

        $txId = FixtureIds::id('MANZA_FIXTURE_TRANSACTION_ID');
        $client->accounts->getTransaction($accountId, $txId);
    }

    public function testCustomers(): void
    {
        $client = $this->replayClient(
            'customers/list',
            'customers/get',
            'customers/create',
            'customers/update',
            'customers/delete',
        );

        $client->customers->list();

        $customerId = FixtureIds::id('MANZA_FIXTURE_CUSTOMER_ID');
        $resp = $client->customers->get($customerId);
        $this->assertIsString($resp->body['id'] ?? null, 'expected string id');
    }

    public function testInvoices(): void
    {
        $client = $this->replayClient('invoices/list', 'invoices/get');

        $page = $client->invoices->list();
        $this->assertNotEmpty($page->data, 'expected data rows');

        $invoiceId = FixtureIds::id('MANZA_FIXTURE_INVOICE_ID');
        $client->invoices->get($invoiceId);
    }

    /**
     * Fixed dates keep the recorded body stable. The API refuses an issue
     * date in a month before the entity's newest invoice number (the fixture
     * entity has one in November 2026, maybe December by now) or more than a
     * month ahead.
     */
    public function testInvoicesCreatePaidIntoTheAccountAskingForAPaymentLink(): void
    {
        $client = $this->replayClient('invoices/create');

        $resp = $client->invoices->create([
            'customer_id' => FixtureIds::id('MANZA_FIXTURE_CUSTOMER_ID'),
            'account_id' => FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
            'currency_code' => 'MAD',
            'issue_date' => '2026-12-01',
            'due_date' => '2026-12-31',
            'generate_payment_link' => true,
            'items' => [
                ['description' => 'SDK fixture line', 'quantity' => 1, 'unit_price' => '100.00'],
            ],
        ]);

        $this->assertSame(201, $resp->status);
        $this->assertTrue($resp->body['generate_payment_link'] ?? null);
        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'), $resp->body['account']['id'] ?? null);
    }

    /**
     * An invoice is paid into one of the entity's accounts: a create without
     * one is refused as not approvable (`type` "state_error"). An account_id
     * that is not the entity's is refused with `param` "account_id".
     */
    public function testInvoicesCreateWithoutAnAccountIdIsAValidationError(): void
    {
        $client = $this->replayClient('invoices/create_without_account');

        try {
            $client->invoices->create([
                'customer_id' => FixtureIds::id('MANZA_FIXTURE_CUSTOMER_ID'),
                'currency_code' => 'MAD',
                'issue_date' => '2026-05-03',
                'due_date' => '2026-06-03',
                'items' => [
                    ['description' => 'SDK fixture line', 'quantity' => 1, 'unit_price' => '100.00'],
                ],
            ]);
            $this->fail('expected a validation ApiException');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('validation', $e->kind);
            $this->assertSame('state_error', $e->type);
            // The account refusal, not a date one (also state_error).
            $this->assertNull($e->param);
            $this->assertMatchesRegularExpression('/compte bancaire|bank account/i', $e->getMessage());
        }
    }

    /** Only a boolean (or "true"/"false"/"1"/"0") is taken: any other text is refused before anything is created. */
    public function testInvoicesCreateWithANonBooleanGeneratePaymentLinkIsA400(): void
    {
        $client = $this->replayClient('invoices/create_invalid_generate_payment_link');

        try {
            $client->invoices->create([
                'customer_id' => FixtureIds::id('MANZA_FIXTURE_CUSTOMER_ID'),
                'account_id' => FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
                'currency_code' => 'MAD',
                'issue_date' => '2026-05-03',
                'due_date' => '2026-06-03',
                'generate_payment_link' => 'yes please',
                'items' => [
                    ['description' => 'SDK fixture line', 'quantity' => 1, 'unit_price' => '100.00'],
                ],
            ]);
            $this->fail('expected a validation ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->status);
            $this->assertSame('validation', $e->kind);
            $this->assertStringContainsString('generate_payment_link', $e->getMessage());
        }
    }

    /** A reference holds at most 64 characters; a longer one is refused and nothing is created. */
    public function testInvoicesCreateWithAReferenceOver64CharactersIsAValidationErrorWithParamReference(): void
    {
        $client = $this->replayClient('invoices/create_long_reference');

        try {
            $client->invoices->create([
                'customer_id' => FixtureIds::id('MANZA_FIXTURE_CUSTOMER_ID'),
                'account_id' => FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
                'currency_code' => 'MAD',
                'issue_date' => '2026-12-01',
                'due_date' => '2026-12-31',
                'reference' => str_repeat('R', 65),
                'items' => [
                    ['description' => 'SDK fixture line', 'quantity' => 1, 'unit_price' => '100.00'],
                ],
            ]);
            $this->fail('expected a validation ApiException');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('validation', $e->kind);
            $this->assertSame('reference', $e->param);
        }
    }

    public function testInvoicesUpdate(): void
    {
        $client = $this->replayClient('invoices/update');

        $resp = $client->invoices->update(FixtureIds::id('MANZA_FIXTURE_INVOICE_ID'), [
            'account_id' => FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
            'notes' => 'updated by SDK fixture spec',
            'generate_payment_link' => true,
        ]);

        $this->assertSame(200, $resp->status);
        $this->assertTrue($resp->body['generate_payment_link'] ?? null);
        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'), $resp->body['account']['id'] ?? null);
    }

    public function testInvoicesHaveNoCreatePaymentLinkGeneratePaymentLinkOnCreateOrUpdateReplacedIt(): void
    {
        $this->assertFalse(method_exists(\Manza\Resources\Invoices::class, 'createPaymentLink'));
    }

    public function testPaymentLinks(): void
    {
        $client = $this->replayClient(
            'payment_links/list',
            'payment_links/get',
            'payment_links/create',
            'payment_links/cancel',
        );

        $client->paymentLinks->list();

        $resp = $client->paymentLinks->create([
            'account_id' => FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
            'amount' => '100.00',
            'title' => 'SDK fixture',
            'description' => 'Created by zazu-ruby fixture spec',
            'link_type' => 'single',
        ]);
        $this->assertSame(201, $resp->status);

        $client->paymentLinks->cancel(FixtureIds::id('MANZA_FIXTURE_CANCELLABLE_PAYMENT_LINK_ID'));
    }

    /** Read-only, so it shares the get cassette. */
    public function testPaymentLinksGetPassesReversedAmountThrough(): void
    {
        $client = $this->replayClient('payment_links/get');

        $resp = $client->paymentLinks->get(FixtureIds::id('MANZA_FIXTURE_PAYMENT_LINK_ID'));

        $this->assertIsString($resp->body['reversed_amount'] ?? null);
    }

    public function testCheckoutSessions(): void
    {
        $client = $this->replayClient('checkout_sessions/create', 'checkout_sessions/get');

        $created = $client->checkoutSessions->create([
            'account_id' => FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
            'amount' => '100.00',
            'success_url' => 'https://example.com/zazu-fixture-success?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => 'https://example.com/zazu-fixture-cancel',
            'description' => 'Created by zazu-ruby fixture spec',
            'customer_email' => 'fixture@example.com',
            'metadata' => ['order_id' => 'ORD-FIXTURE'],
        ]);
        $this->assertSame(201, $created->status);
        $this->assertIsString($created->body['id'] ?? null, 'expected string id');
        $this->assertIsString($created->body['url'] ?? null, 'expected string url');
        $this->assertSame('open', $created->body['status'] ?? null);

        $resp = $client->checkoutSessions->get(FixtureIds::id('MANZA_FIXTURE_CHECKOUT_SESSION_ID'));

        $this->assertIsString($resp->body['id'] ?? null, 'expected string id');
        $this->assertIsString($resp->body['status'] ?? null, 'expected string status');
    }

    /**
     * Read-only, so it shares the get cassette. The fixture session is never
     * paid: its `transaction`, and so `transaction.reversals`, is null.
     */
    public function testCheckoutSessionsGetPassesReversedAmountThrough(): void
    {
        $client = $this->replayClient('checkout_sessions/get');

        $resp = $client->checkoutSessions->get(FixtureIds::id('MANZA_FIXTURE_CHECKOUT_SESSION_ID'));

        $this->assertIsString($resp->body['reversed_amount'] ?? null);
    }

    public function testWebhookEndpoints(): void
    {
        $client = $this->replayClient('webhook_endpoints/list', 'webhook_endpoints/get');

        $client->webhookEndpoints->list();
        $client->webhookEndpoints->get(FixtureIds::id('MANZA_FIXTURE_WEBHOOK_ID'));

        $this->addToAssertionCount(1); // both calls matched their cassette interactions
    }

    /**
     * The seeded endpoint has no failed delivery yet (one fails only after
     * ~28h of retries), so this records the answer's shape with count 0.
     */
    public function testWebhookEndpointsRetryFailedAnswers202QueuedWithTheCount(): void
    {
        $client = $this->replayClient('webhook_endpoints/retry_failed');

        $resp = $client->webhookEndpoints->retryFailed(FixtureIds::id('MANZA_FIXTURE_WEBHOOK_ID'));

        $this->assertSame(202, $resp->status);
        $this->assertSame(['status' => 'queued', 'count' => 0], $resp->body);
    }

    public function testWebhookEndpointsRetryFailedOnADisabledEndpointIsAStateError(): void
    {
        $client = $this->replayClient('webhook_endpoints/retry_failed_disabled');

        try {
            $client->webhookEndpoints->retryFailed(FixtureIds::id('MANZA_FIXTURE_DISABLED_WEBHOOK_ID'));
            $this->fail('expected a validation ApiException');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('validation', $e->kind);
            $this->assertSame('state_error', $e->type);
        }
    }

    public function testPaymentsCreateCarriesClientReferenceAndTransferMethod(): void
    {
        $client = $this->replayClient('payments/create');

        $resp = $client->payments->create([
            'account_id' => FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
            'beneficiary_id' => FixtureIds::id('MANZA_FIXTURE_BENEFICIARY_ID'),
            'amount' => '10.00',
            'payment_reference' => 'SDK fixture',
            'internal_notes' => '[zazu-ruby-fixture] create spec - do not approve',
            'client_reference' => FixtureIds::id('MANZA_FIXTURE_CLIENT_REFERENCE'),
            'transfer_method' => 'standard',
        ]);

        $this->assertSame(201, $resp->status);
        $this->assertSame('requested', $resp->body['status'] ?? null);
        $this->assertSame(
            FixtureIds::id('MANZA_FIXTURE_CLIENT_REFERENCE'),
            $resp->body['client_reference'] ?? null,
        );
        $this->assertSame('standard', $resp->body['transfer_method'] ?? null);
        // Inside the envelope: the challenge went to the authorizer.
        $this->assertSame('pending', $resp->body['authorization']['status'] ?? null);
        $this->assertArrayHasKey('transfer', $resp->body);
        $this->assertNull($resp->body['transfer'], 'expected null transfer before approval');
    }

    public function testPaymentsCreateDuplicateRaisesConflict(): void
    {
        $client = $this->replayClient('payments/create_duplicate');

        try {
            $client->payments->create([
                'account_id' => FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
                'beneficiary_id' => FixtureIds::id('MANZA_FIXTURE_BENEFICIARY_ID'),
                'amount' => '10.00',
                'client_reference' => FixtureIds::id('MANZA_FIXTURE_AUTHORIZABLE_CLIENT_REFERENCE'),
            ]);
            $this->fail('expected a conflict ApiException');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('conflict', $e->kind);
            $this->assertSame('duplicate_client_reference', $e->type);
            $this->assertSame('client_reference', $e->param);
            $this->assertSame(FixtureIds::id('MANZA_FIXTURE_AUTHORIZABLE_DRAFT_ID'), $e->paymentId);
        }
    }

    public function testPaymentsCreateWithATransferMethodTheMarketDoesNotOfferIsAValidationError(): void
    {
        $client = $this->replayClient('payments/create_invalid_transfer_method');

        try {
            $client->payments->create([
                'account_id' => FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
                'beneficiary_id' => FixtureIds::id('MANZA_FIXTURE_BENEFICIARY_ID'),
                'amount' => '10.00',
                'transfer_method' => 'carrier_pigeon',
            ]);
            $this->fail('expected a validation ApiException');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('validation', $e->kind);
            $this->assertSame('transfer_method', $e->param);
        }
    }

    public function testPaymentsGet(): void
    {
        $client = $this->replayClient('payments/get');

        $got = $client->payments->get(FixtureIds::id('MANZA_FIXTURE_TRANSFER_DRAFT_ID'));

        $this->assertIsString($got->body['id'] ?? null, 'expected string id');
        $this->assertArrayHasKey('status', $got->body);
        $this->assertArrayHasKey('transfer', $got->body);
    }

    public function testPaymentsGetForADraftRefusedAtCreateTime(): void
    {
        $client = $this->replayClient('payments/get_refused');

        $got = $client->payments->get(FixtureIds::id('MANZA_FIXTURE_REFUSED_DRAFT_ID'));

        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_REFUSED_DRAFT_ID'), $got->body['id'] ?? null);
        $this->assertSame('refused', $got->body['authorization']['status'] ?? null);
        $this->assertSame('over_transfer_limit', $got->body['authorization']['refusal_reason'] ?? null);
    }

    public function testPaymentsAuthorizeWithBadSignature(): void
    {
        $client = $this->signatureReplayClient('payments/authorize_bad_signature');

        try {
            $client->payments->authorize(
                FixtureIds::id('MANZA_FIXTURE_BAD_SIGNATURE_DRAFT_ID'),
                FixtureIds::id('MANZA_FIXTURE_BAD_SIGNATURE_AUTHORIZATION_ID'),
                str_repeat('0', 64),
            );
            $this->fail('expected a validation ApiException');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('validation', $e->kind);
            $this->assertSame('invalid_signature', $e->type);
        }
    }

    public function testPaymentsAuthorizeWithTheCreatingKey(): void
    {
        $client = $this->signatureReplayClient('payments/authorize_same_key');

        try {
            $client->payments->authorize(
                FixtureIds::id('MANZA_FIXTURE_AUTHORIZABLE_DRAFT_ID'),
                FixtureIds::id('MANZA_FIXTURE_AUTHORIZABLE_AUTHORIZATION_ID'),
                str_repeat('0', 64),
            );
            $this->fail('expected a forbidden ApiException');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->status);
            $this->assertSame('forbidden', $e->kind);
            $this->assertSame('same_key_forbidden', $e->type);
        }
    }

    public function testPaymentsAuthorize(): void
    {
        $client = $this->signatureReplayClient('payments/authorize');
        $draftId = FixtureIds::id('MANZA_FIXTURE_AUTHORIZABLE_DRAFT_ID');
        $input = TransferAuthorization::signatureInput(
            paymentId: $draftId,
            nonce: FixtureIds::id('MANZA_FIXTURE_AUTHORIZABLE_NONCE'),
            amount: '10.0',
            currencyCode: 'MAD',
            accountId: FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
            payee: TransferAuthorization::payeeFor(
                externalAccountId: FixtureIds::id('MANZA_FIXTURE_TRUSTED_EXTERNAL_ACCOUNT_ID'),
            ),
            clientReference: FixtureIds::id('MANZA_FIXTURE_AUTHORIZABLE_CLIENT_REFERENCE'),
            transferMethod: 'standard',
        );

        $resp = $client->payments->authorize(
            $draftId,
            FixtureIds::id('MANZA_FIXTURE_AUTHORIZABLE_AUTHORIZATION_ID'),
            TransferAuthorization::sign('test-secret-only-used-during-recording', $input),
        );

        $this->assertSame(200, $resp->status);
        $this->assertSame($draftId, $resp->body['id'] ?? null);
        $this->assertSame('authorized', $resp->body['authorization']['status'] ?? null);
    }

    /**
     * The fresh bank account was never trusted; with "Approve transfers to
     * new payees" on, the authorizer approves it and the signature trusts it.
     */
    public function testPaymentsAuthorizeATransferToANewPayee(): void
    {
        $client = $this->signatureReplayClient('payments/authorize_new_payee');
        $draftId = FixtureIds::id('MANZA_FIXTURE_NEW_PAYEE_DRAFT_ID');
        $input = TransferAuthorization::signatureInput(
            paymentId: $draftId,
            nonce: FixtureIds::id('MANZA_FIXTURE_NEW_PAYEE_NONCE'),
            amount: '10.0',
            currencyCode: 'MAD',
            accountId: FixtureIds::id('MANZA_FIXTURE_ACCOUNT_ID'),
            payee: TransferAuthorization::payeeFor(
                externalAccountId: FixtureIds::id('MANZA_FIXTURE_EXTERNAL_ACCOUNT_ID'),
            ),
            clientReference: FixtureIds::id('MANZA_FIXTURE_NEW_PAYEE_CLIENT_REFERENCE'),
            transferMethod: 'standard',
        );

        $resp = $client->payments->authorize(
            $draftId,
            FixtureIds::id('MANZA_FIXTURE_NEW_PAYEE_AUTHORIZATION_ID'),
            TransferAuthorization::sign('test-secret-only-used-during-recording', $input),
        );

        $this->assertSame(200, $resp->status);
        $this->assertSame($draftId, $resp->body['id'] ?? null);
        $this->assertSame('authorized', $resp->body['authorization']['status'] ?? null);
    }

    /** Recorded after the new-payee authorize: its signature trusted the payee. */
    public function testTheNewPayeesBankAccountIsTrustedAfterwards(): void
    {
        $client = $this->replayClient('beneficiaries/get_external_account_trusted');

        $resp = $client->beneficiaries->getExternalAccount(
            FixtureIds::id('MANZA_FIXTURE_CREATED_BENEFICIARY_ID'),
            FixtureIds::id('MANZA_FIXTURE_EXTERNAL_ACCOUNT_ID'),
        );

        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_EXTERNAL_ACCOUNT_ID'), $resp->body['id'] ?? null);
        $this->assertTrue($resp->body['trusted'] ?? null);
    }

    public function testPaymentsDecline(): void
    {
        $client = $this->replayClient('payments/decline');

        $resp = $client->payments->decline(
            FixtureIds::id('MANZA_FIXTURE_DECLINABLE_DRAFT_ID'),
            FixtureIds::id('MANZA_FIXTURE_DECLINABLE_AUTHORIZATION_ID'),
            'SDK fixture',
        );

        $this->assertSame(200, $resp->status);
        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_DECLINABLE_AUTHORIZATION_ID'), $resp->body['id'] ?? null);
        $this->assertSame('declined', $resp->body['status'] ?? null);
        $this->assertIsString($resp->body['declined_at'] ?? null);
    }

    public function testBeneficiaries(): void
    {
        $client = $this->replayClient('beneficiaries/list', 'beneficiaries/get');

        $page = $client->beneficiaries->list();
        $this->assertNotEmpty($page->data, 'expected at least one beneficiary');
        $this->assertIsArray(
            $page->data[0]['external_accounts'] ?? null,
            'expected embedded external_accounts',
        );

        $resp = $client->beneficiaries->get(FixtureIds::id('MANZA_FIXTURE_BENEFICIARY_ID'));
        $this->assertIsString($resp->body['id'] ?? null, 'expected string id');
        $this->assertIsArray($resp->body['external_accounts'] ?? null);
    }

    public function testBeneficiariesCreate(): void
    {
        $client = $this->replayClient('beneficiaries/create');

        $resp = $client->beneficiaries->create([
            'beneficiary_type' => 'business',
            'company_name' => 'Manza Fixture Beneficiary spec',
            'email' => 'fixture-beneficiary-spec@example.com',
        ]);

        $this->assertSame(201, $resp->status);
        $this->assertSame('business', $resp->body['beneficiary_type'] ?? null);
        $this->assertSame([], $resp->body['external_accounts'] ?? null);
    }

    public function testBeneficiariesListExternalAccounts(): void
    {
        $client = $this->replayClient('beneficiaries/list_external_accounts');

        $page = $client->beneficiaries->listExternalAccounts(
            FixtureIds::id('MANZA_FIXTURE_CREATED_BENEFICIARY_ID'),
        );

        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_EXTERNAL_ACCOUNT_ID'), $page->data[0]['id'] ?? null);
        $this->assertIsString($page->data[0]['account_number'] ?? null);
        $this->assertFalse($page->hasMore);
        $this->assertNull($page->next());
    }

    public function testBeneficiariesGetExternalAccount(): void
    {
        $client = $this->replayClient('beneficiaries/get_external_account');

        $resp = $client->beneficiaries->getExternalAccount(
            FixtureIds::id('MANZA_FIXTURE_CREATED_BENEFICIARY_ID'),
            FixtureIds::id('MANZA_FIXTURE_EXTERNAL_ACCOUNT_ID'),
        );

        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_EXTERNAL_ACCOUNT_ID'), $resp->body['id'] ?? null);
        $this->assertArrayHasKey('default', $resp->body);
    }

    public function testBeneficiariesCreateExternalAccount(): void
    {
        $client = $this->replayClient('beneficiaries/create_external_account');

        $resp = $client->beneficiaries->createExternalAccount(
            FixtureIds::id('MANZA_FIXTURE_CREATED_BENEFICIARY_ID'),
            [
                'account_number' => FixtureIds::id('MANZA_FIXTURE_NEW_ACCOUNT_NUMBER'),
                'name' => 'Fixture Secondary Account',
            ],
        );

        $this->assertSame(201, $resp->status);
        $this->assertSame('Fixture Secondary Account', $resp->body['name'] ?? null);
        $this->assertFalse($resp->body['default'] ?? null);
    }

    public function testPayeeTrustRequestsCreate(): void
    {
        $client = $this->replayClient('payee_trust_requests/create');

        $resp = $client->payeeTrustRequests->create([FixtureIds::id('MANZA_FIXTURE_EXTERNAL_ACCOUNT_ID')]);

        $this->assertSame(201, $resp->status);
        $this->assertSame('pending', $resp->body['status'] ?? null);
        $this->assertSame(
            [FixtureIds::id('MANZA_FIXTURE_EXTERNAL_ACCOUNT_ID')],
            $resp->body['external_account_ids'] ?? null,
        );
    }

    public function testPayeeTrustRequestsGet(): void
    {
        $client = $this->replayClient('payee_trust_requests/get');

        $resp = $client->payeeTrustRequests->get(FixtureIds::id('MANZA_FIXTURE_PAYEE_TRUST_REQUEST_ID'));

        $this->assertSame(FixtureIds::id('MANZA_FIXTURE_PAYEE_TRUST_REQUEST_ID'), $resp->body['id'] ?? null);
        $this->assertArrayHasKey('resolved_at', $resp->body);
        $this->assertNull($resp->body['resolved_at']);
    }

    public function testTransferAuthorizerGet(): void
    {
        $client = $this->replayClient('transfer_authorizer/get');

        $resp = $client->transferAuthorizer->get();

        $this->assertSame(200, $resp->status);
        $this->assertSame('active', $resp->body['status'] ?? null);
        $this->assertArrayHasKey('suspension_reason', $resp->body);
        $this->assertNull($resp->body['suspension_reason']);
        $this->assertSame('MAD', $resp->body['currency_code'] ?? null);
        foreach (['per_transfer_limit', 'daily_limit', 'daily_authorized_total', 'secret_expires_at', 'webhook_endpoint_id', 'enrolled_at'] as $key) {
            $this->assertArrayHasKey($key, $resp->body);
        }
        // "Approve transfers to new payees" is on for the fixture entity (setup step 6).
        $this->assertTrue($resp->body['trust_new_payees'] ?? null);
        $this->assertIsString($resp->body['new_payee_limit'] ?? null);
    }
}
