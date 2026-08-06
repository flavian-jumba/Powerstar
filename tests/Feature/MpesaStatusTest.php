<?php

use App\Models\MpesaTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

it('returns the locally stored status without calling daraja', function () {
    Http::fake();

    $transaction = MpesaTransaction::create([
        'checkout_request_id' => 'ws_CO_status_1',
        'phone_number' => '254708374149',
        'amount' => 250,
        'status' => 'success',
        'mpesa_receipt_number' => 'RJK1A2B3C4',
        'transaction_date' => now(),
        'result_code' => '0',
        'result_description' => 'The service request is processed successfully.',
    ]);

    $this->getJson('/api/mpesa/status/ws_CO_status_1')
        ->assertOk()
        ->assertJson([
            'status' => 'success',
            'mpesa_receipt_number' => 'RJK1A2B3C4',
            'amount' => '250.00',
            'phone_number' => '254708374149',
            'result_description' => 'The service request is processed successfully.',
        ])
        ->assertJsonStructure([
            'status', 'mpesa_receipt_number', 'amount',
            'phone_number', 'result_description', 'updated_at',
        ]);

    expect($transaction->fresh()->status)->toBe('success');

    // The polling endpoint must never reach out to Safaricom.
    Http::assertNothingSent();
});

it('reports a still pending transaction', function () {
    Http::fake();

    MpesaTransaction::create([
        'checkout_request_id' => 'ws_CO_status_2',
        'phone_number' => '254708374149',
        'amount' => 10,
        'status' => 'pending',
    ]);

    $this->getJson('/api/mpesa/status/ws_CO_status_2')
        ->assertOk()
        ->assertJson([
            'status' => 'pending',
            'mpesa_receipt_number' => null,
            'result_description' => null,
        ]);

    Http::assertNothingSent();
});

it('returns 404 for an unknown checkout request id', function () {
    Http::fake();

    $this->getJson('/api/mpesa/status/ws_CO_does_not_exist')
        ->assertNotFound()
        ->assertJson(['message' => 'Transaction not found.']);

    Http::assertNothingSent();
});

it('serves the payment page', function () {
    $this->get('/pay')
        ->assertOk()
        ->assertSee('M-Pesa Payment')
        ->assertSee('Pay Now')
        ->assertSee('0712345678')
        ->assertSee('/api/mpesa/stk-push', escape: false)
        ->assertSee('/api/mpesa/status/', escape: false);
});

it('shows the sandbox hint only in the sandbox environment', function () {
    config()->set('mpesa.env', 'sandbox');
    $this->get('/pay')->assertOk()->assertSee('Sandbox test number');

    config()->set('mpesa.env', 'production');
    $this->get('/pay')->assertOk()->assertDontSee('Sandbox test number');
});

it('exposes the payment page under a named route', function () {
    expect(route('mpesa.pay', absolute: false))->toBe('/pay');
});
