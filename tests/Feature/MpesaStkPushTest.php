<?php

use App\Models\MpesaTransaction;
use App\Services\MpesaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('mpesa', [
        'env' => 'sandbox',
        'base_url' => 'https://sandbox.safaricom.co.ke',
        'consumer_key' => 'test-consumer-key',
        'consumer_secret' => 'test-consumer-secret',
        'shortcode' => '174379',
        'passkey' => 'test-passkey',
        'callback_url' => 'https://example.test/api/mpesa/callback',
        'timeout' => 30,
        'token_cache_key' => 'mpesa_access_token',
        'token_cache_ttl' => 3300,
    ]);
});

/**
 * Fake the OAuth endpoint plus an STK push response.
 *
 * @param  array<string, mixed>  $push
 */
function fakeDaraja(array $push, int $pushStatus = 200): void
{
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/*' => Http::response([
            'access_token' => 'test-access-token',
            'expires_in' => '3599',
        ]),
        'sandbox.safaricom.co.ke/mpesa/stkpush/*' => Http::response($push, $pushStatus),
    ]);
}

/**
 * @return array<string, mixed>
 */
function acceptedPush(): array
{
    return [
        'MerchantRequestID' => '29115-34620561-1',
        'CheckoutRequestID' => 'ws_CO_191220191020363925',
        'ResponseCode' => '0',
        'ResponseDescription' => 'Success. Request accepted for processing',
        'CustomerMessage' => 'Success. Request accepted for processing',
    ];
}

it('initiates an stk push and stores a pending transaction', function () {
    fakeDaraja(acceptedPush());

    $response = $this->postJson('/api/mpesa/stk-push', [
        'phone' => '0708374149',
        'amount' => 100,
        'account_reference' => 'INV-001',
    ]);

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'checkout_request_id' => 'ws_CO_191220191020363925',
        ])
        ->assertJsonStructure(['success', 'message', 'checkout_request_id', 'transaction_id']);

    $transaction = MpesaTransaction::sole();

    expect($transaction->status)->toBe('pending')
        ->and($transaction->phone_number)->toBe('254708374149')
        ->and($transaction->merchant_request_id)->toBe('29115-34620561-1')
        ->and($transaction->checkout_request_id)->toBe('ws_CO_191220191020363925')
        ->and((float) $transaction->amount)->toBe(100.0)
        ->and($transaction->account_reference)->toBe('INV-001');
});

it('sends daraja a correctly shaped payload', function () {
    $this->travelTo(now()->setDate(2026, 8, 6)->setTime(14, 35, 12));

    fakeDaraja(acceptedPush());

    $this->postJson('/api/mpesa/stk-push', [
        'phone' => '+254708374149',
        // A decimal amount must reach Daraja as a whole number.
        'amount' => 100.75,
        'account_reference' => 'INV-001',
    ])->assertOk();

    Http::assertSent(function (Request $request) {
        if (! str_contains($request->url(), '/mpesa/stkpush/v1/processrequest')) {
            return false;
        }

        $body = $request->data();

        expect($body['BusinessShortCode'])->toBe('174379')
            ->and($body['Timestamp'])->toBe('20260806143512')
            ->and($body['Password'])->toBe(base64_encode('174379test-passkey20260806143512'))
            ->and($body['TransactionType'])->toBe('CustomerPayBillOnline')
            ->and($body['Amount'])->toBe(100)
            ->and($body['PartyA'])->toBe('254708374149')
            ->and($body['PartyB'])->toBe('174379')
            ->and($body['PhoneNumber'])->toBe('254708374149')
            ->and($body['CallBackURL'])->toBe('https://example.test/api/mpesa/callback')
            ->and($body['AccountReference'])->toBe('INV-001')
            ->and($request->hasHeader('Authorization', 'Bearer test-access-token'))->toBeTrue();

        return true;
    });
});

it('truncates an account reference longer than 12 characters', function () {
    fakeDaraja(acceptedPush());

    app(MpesaService::class)->stkPush('0708374149', 10, 'THIS-REFERENCE-IS-TOO-LONG', 'Test');

    Http::assertSent(function (Request $request) {
        return str_contains($request->url(), 'stkpush')
            && $request->data()['AccountReference'] === 'THIS-REFEREN';
    });
});

it('caches the access token across calls', function () {
    fakeDaraja(acceptedPush());

    $service = app(MpesaService::class);
    $service->stkPush('0708374149', 10, 'REF', 'Test');
    $service->stkPush('0708374149', 20, 'REF', 'Test');

    expect(Cache::get('mpesa_access_token'))->toBe('test-access-token');

    // Two pushes, but the token should only have been fetched once.
    $tokenCalls = 0;
    Http::assertSent(function (Request $request) use (&$tokenCalls) {
        if (str_contains($request->url(), '/oauth/v1/generate')) {
            $tokenCalls++;
        }

        return true;
    });

    expect($tokenCalls)->toBe(1);
});

it('never writes the password or access token to the log', function () {
    fakeDaraja(acceptedPush());

    $logged = [];
    Log::listen(function ($message) use (&$logged) {
        $logged[] = json_encode($message->context);
    });

    app(MpesaService::class)->stkPush('0708374149', 10, 'REF', 'Test');

    $all = implode("\n", $logged);

    expect($all)->not->toContain('test-passkey')
        ->and($all)->not->toContain('test-access-token')
        ->and($all)->not->toContain(base64_encode('174379test-passkey'))
        ->and($all)->toContain('***REDACTED***');
});

it('rejects a push that daraja does not accept', function () {
    fakeDaraja([
        'ResponseCode' => '1',
        'ResponseDescription' => 'Invalid Amount',
    ]);

    $this->postJson('/api/mpesa/stk-push', [
        'phone' => '0708374149',
        'amount' => 1,
    ])->assertStatus(422)
        ->assertJson(['success' => false, 'message' => 'Invalid Amount']);

    expect(MpesaTransaction::count())->toBe(0);
});

it('returns 422 for an unusable phone number', function () {
    fakeDaraja(acceptedPush());

    $this->postJson('/api/mpesa/stk-push', [
        'phone' => '12345',
        'amount' => 100,
    ])->assertStatus(422)->assertJson(['success' => false]);

    expect(MpesaTransaction::count())->toBe(0);
});

it('returns 500 when daraja is unreachable', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/*' => Http::response([
            'access_token' => 'test-access-token',
        ]),
        'sandbox.safaricom.co.ke/mpesa/stkpush/*' => Http::response(['errorMessage' => 'Bad Gateway'], 502),
    ]);

    $this->postJson('/api/mpesa/stk-push', [
        'phone' => '0708374149',
        'amount' => 100,
    ])->assertStatus(500)->assertJson(['success' => false]);

    expect(MpesaTransaction::count())->toBe(0);
});

it('fails when daraja returns no access token', function () {
    Http::fake([
        'sandbox.safaricom.co.ke/oauth/*' => Http::response(['error' => 'invalid_client'], 400),
    ]);

    expect(fn () => app(MpesaService::class)->generateAccessToken())
        ->toThrow(RuntimeException::class, 'Unable to generate M-Pesa access token');
});

it('validates the push request payload', function (array $payload, string $invalidField) {
    $this->postJson('/api/mpesa/stk-push', $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors($invalidField);
})->with([
    'missing phone' => [['amount' => 100], 'phone'],
    'missing amount' => [['phone' => '0708374149'], 'amount'],
    'amount below minimum' => [['phone' => '0708374149', 'amount' => 0], 'amount'],
    'amount not numeric' => [['phone' => '0708374149', 'amount' => 'abc'], 'amount'],
    'reference too long' => [
        ['phone' => '0708374149', 'amount' => 100, 'account_reference' => 'WAY-TOO-LONG-REFERENCE'],
        'account_reference',
    ],
]);

it('reconciles local status through the stk query endpoint', function () {
    $transaction = MpesaTransaction::create([
        'checkout_request_id' => 'ws_CO_query_1',
        'phone_number' => '254708374149',
        'amount' => 100,
        'status' => 'pending',
    ]);

    Http::fake([
        'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-access-token']),
        'sandbox.safaricom.co.ke/mpesa/stkpushquery/*' => Http::response([
            'ResponseCode' => '0',
            'ResultCode' => '1032',
            'ResultDesc' => 'Request cancelled by user',
        ]),
    ]);

    $this->getJson('/api/mpesa/stk-query/ws_CO_query_1')
        ->assertOk()
        ->assertJson([
            'success' => true,
            'status' => 'cancelled',
            'result_code' => '1032',
        ]);

    expect($transaction->fresh()->status)->toBe('cancelled')
        ->and($transaction->fresh()->result_description)->toBe('Request cancelled by user');
});

it('does not downgrade an already successful transaction on query', function () {
    $transaction = MpesaTransaction::create([
        'checkout_request_id' => 'ws_CO_query_2',
        'phone_number' => '254708374149',
        'amount' => 100,
        'status' => 'success',
        'mpesa_receipt_number' => 'RJK1A2B3C4',
    ]);

    Http::fake([
        'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'test-access-token']),
        'sandbox.safaricom.co.ke/mpesa/stkpushquery/*' => Http::response([
            'ResultCode' => '1037',
            'ResultDesc' => 'DS timeout',
        ]),
    ]);

    $this->getJson('/api/mpesa/stk-query/ws_CO_query_2')->assertOk();

    expect($transaction->fresh()->status)->toBe('success')
        ->and($transaction->fresh()->mpesa_receipt_number)->toBe('RJK1A2B3C4');
});
