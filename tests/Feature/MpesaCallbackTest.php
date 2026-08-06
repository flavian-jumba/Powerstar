<?php

use App\Models\MpesaCallbackLog;
use App\Models\MpesaTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Build a transaction awaiting its callback.
 */
function pendingTransaction(string $checkoutRequestId = 'ws_CO_191220191020363925'): MpesaTransaction
{
    return MpesaTransaction::create([
        'merchant_request_id' => '29115-34620561-1',
        'checkout_request_id' => $checkoutRequestId,
        'phone_number' => '254708374149',
        'amount' => 100,
        'account_reference' => 'INV-001',
        'status' => 'pending',
    ]);
}

/**
 * A successful STK callback exactly as Safaricom shapes it.
 *
 * @return array<string, mixed>
 */
function successCallback(string $checkoutRequestId = 'ws_CO_191220191020363925'): array
{
    return [
        'Body' => [
            'stkCallback' => [
                'MerchantRequestID' => '29115-34620561-1',
                'CheckoutRequestID' => $checkoutRequestId,
                'ResultCode' => 0,
                'ResultDesc' => 'The service request is processed successfully.',
                'CallbackMetadata' => [
                    'Item' => [
                        ['Name' => 'Amount', 'Value' => 100.00],
                        ['Name' => 'MpesaReceiptNumber', 'Value' => 'RJK1A2B3C4'],
                        ['Name' => 'TransactionDate', 'Value' => 20260806143512],
                        ['Name' => 'PhoneNumber', 'Value' => 254708374149],
                    ],
                ],
            ],
        ],
    ];
}

/**
 * A non-successful STK callback, which carries no metadata.
 *
 * @return array<string, mixed>
 */
function failedCallback(int $resultCode, string $desc): array
{
    return [
        'Body' => [
            'stkCallback' => [
                'MerchantRequestID' => '29115-34620561-1',
                'CheckoutRequestID' => 'ws_CO_191220191020363925',
                'ResultCode' => $resultCode,
                'ResultDesc' => $desc,
            ],
        ],
    ];
}

it('marks a transaction successful and stores the receipt', function () {
    $transaction = pendingTransaction();

    $this->postJson('/api/mpesa/callback', successCallback())
        ->assertOk()
        ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

    $transaction->refresh();

    expect($transaction->status)->toBe('success')
        ->and($transaction->mpesa_receipt_number)->toBe('RJK1A2B3C4')
        ->and((float) $transaction->amount)->toBe(100.0)
        ->and($transaction->phone_number)->toBe('254708374149')
        ->and($transaction->result_code)->toBe('0')
        ->and($transaction->transaction_date->format('Y-m-d H:i:s'))->toBe('2026-08-06 14:35:12');
});

it('maps result code 1032 to cancelled', function () {
    $transaction = pendingTransaction();

    $this->postJson('/api/mpesa/callback', failedCallback(1032, 'Request cancelled by user'))
        ->assertOk();

    $transaction->refresh();

    expect($transaction->status)->toBe('cancelled')
        ->and($transaction->result_code)->toBe('1032')
        ->and($transaction->result_description)->toBe('Request cancelled by user')
        ->and($transaction->mpesa_receipt_number)->toBeNull();
});

it('maps result code 1037 to failed', function () {
    $transaction = pendingTransaction();

    $this->postJson('/api/mpesa/callback', failedCallback(1037, 'DS timeout user cannot be reached'))
        ->assertOk();

    expect($transaction->fresh()->status)->toBe('failed')
        ->and($transaction->fresh()->result_code)->toBe('1037');
});

it('maps any other non-zero result code to failed', function () {
    $transaction = pendingTransaction();

    $this->postJson('/api/mpesa/callback', failedCallback(1, 'The balance is insufficient'))
        ->assertOk();

    expect($transaction->fresh()->status)->toBe('failed')
        ->and($transaction->fresh()->result_description)->toBe('The balance is insufficient');
});

it('logs the raw payload before parsing', function () {
    pendingTransaction();

    $this->postJson('/api/mpesa/callback', successCallback())->assertOk();

    $log = MpesaCallbackLog::sole();

    expect($log->checkout_request_id)->toBe('ws_CO_191220191020363925')
        ->and($log->processed)->toBeTrue()
        ->and($log->payload)->toBeArray()
        ->and(data_get($log->payload, 'Body.stkCallback.ResultCode'))->toBe(0);
});

it('still persists the raw payload when the body is malformed', function () {
    $this->postJson('/api/mpesa/callback', ['unexpected' => 'shape'])
        ->assertOk()
        ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

    $log = MpesaCallbackLog::sole();

    expect($log->payload)->toBe(['unexpected' => 'shape'])
        ->and($log->checkout_request_id)->toBeNull()
        ->and($log->processed)->toBeFalse();
});

it('returns 200 for a callback with no matching transaction', function () {
    $this->postJson('/api/mpesa/callback', successCallback('ws_CO_unknown'))
        ->assertOk()
        ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

    expect(MpesaCallbackLog::sole()->processed)->toBeTrue()
        ->and(MpesaTransaction::count())->toBe(0);
});

it('ignores a duplicate callback for an already successful transaction', function () {
    $transaction = pendingTransaction();

    // Safaricom retries, so the same callback can arrive more than once.
    $this->postJson('/api/mpesa/callback', successCallback())->assertOk();
    $firstUpdatedAt = $transaction->fresh()->updated_at;

    $this->travel(5)->seconds();

    $this->postJson('/api/mpesa/callback', failedCallback(1032, 'Request cancelled by user'))
        ->assertOk();

    $transaction->refresh();

    expect($transaction->status)->toBe('success')
        ->and($transaction->mpesa_receipt_number)->toBe('RJK1A2B3C4')
        ->and($transaction->result_code)->toBe('0')
        ->and($transaction->updated_at->eq($firstUpdatedAt))->toBeTrue()
        ->and(MpesaCallbackLog::count())->toBe(2)
        ->and(MpesaCallbackLog::where('processed', true)->count())->toBe(2);
});

it('accepts the callback without any csrf token or authentication', function () {
    pendingTransaction();

    // Posted as a plain form-encoded request with no token, exactly as
    // Safaricom's servers would send it.
    $this->post('/api/mpesa/callback', successCallback())->assertOk();

    expect(MpesaTransaction::sole()->status)->toBe('success');
});
