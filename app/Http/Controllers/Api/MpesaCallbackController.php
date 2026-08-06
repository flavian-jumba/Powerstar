<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MpesaCallbackLog;
use App\Models\MpesaTransaction;
use App\Services\MpesaService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class MpesaCallbackController extends Controller
{
    public function __construct(private readonly MpesaService $mpesa) {}

    /**
     * Receive the STK push result callback from Safaricom.
     *
     * This endpoint always answers HTTP 200. Any other status causes Safaricom
     * to retry the callback indefinitely, so failures are logged rather than
     * surfaced to the caller.
     */
    public function stkCallback(Request $request): JsonResponse
    {
        $payload = $request->all();

        // Persist the raw payload before any parsing so nothing is lost if the
        // structure is unexpected and parsing below throws.
        $log = MpesaCallbackLog::create([
            'checkout_request_id' => data_get($payload, 'Body.stkCallback.CheckoutRequestID'),
            'payload' => $payload,
            'processed' => false,
        ]);

        try {
            $this->process($payload, $log);
        } catch (Throwable $e) {
            Log::error('M-Pesa callback processing failed', [
                'callback_log_id' => $log->id,
                'message' => $e->getMessage(),
            ]);
        }

        return $this->accepted();
    }

    /**
     * Reconcile the local transaction with the callback result.
     *
     * @param  array<string, mixed>  $payload
     */
    private function process(array $payload, MpesaCallbackLog $log): void
    {
        $callback = data_get($payload, 'Body.stkCallback');

        if (! is_array($callback)) {
            Log::warning('M-Pesa callback received without an stkCallback body', [
                'callback_log_id' => $log->id,
            ]);

            return;
        }

        $checkoutRequestId = $callback['CheckoutRequestID'] ?? null;
        $resultCode = $callback['ResultCode'] ?? null;

        $transaction = MpesaTransaction::query()->where('checkout_request_id', $checkoutRequestId)->first();

        if (! $transaction) {
            Log::warning('M-Pesa callback for unknown transaction', [
                'checkout_request_id' => $checkoutRequestId,
                'callback_log_id' => $log->id,
            ]);

            $log->update(['processed' => true]);

            return;
        }

        // Safaricom retries callbacks, so never overwrite a settled payment.
        if ($transaction->isSuccessful()) {
            Log::info('Duplicate M-Pesa callback ignored', [
                'checkout_request_id' => $checkoutRequestId,
                'callback_log_id' => $log->id,
            ]);

            $log->update(['processed' => true]);

            return;
        }

        $attributes = [
            'status' => $this->mpesa->statusForResultCode($resultCode),
            'result_code' => $resultCode === null ? null : (string) $resultCode,
            'result_description' => $callback['ResultDesc'] ?? null,
            'merchant_request_id' => $callback['MerchantRequestID'] ?? $transaction->merchant_request_id,
        ];

        if ((string) $resultCode === '0') {
            $attributes = array_merge($attributes, $this->metadata($callback));
        }

        $transaction->update($attributes);

        $log->update(['processed' => true]);
    }

    /**
     * Pull the settlement details out of the callback metadata items.
     *
     * @param  array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    private function metadata(array $callback): array
    {
        $items = collect(data_get($callback, 'CallbackMetadata.Item', []))
            ->keyBy('Name')
            ->map(fn (array $item) => $item['Value'] ?? null);

        $attributes = [
            'amount' => $items->get('Amount'),
            'mpesa_receipt_number' => $items->get('MpesaReceiptNumber'),
        ];

        if ($phone = $items->get('PhoneNumber')) {
            $attributes['phone_number'] = (string) $phone;
        }

        // Daraja sends the settlement time as a YYYYMMDDHHmmss integer.
        if ($date = $items->get('TransactionDate')) {
            $attributes['transaction_date'] = Carbon::createFromFormat('YmdHis', (string) $date);
        }

        return array_filter($attributes, fn ($value) => $value !== null);
    }

    /**
     * The acknowledgement Safaricom expects for every delivered callback.
     */
    private function accepted(): JsonResponse
    {
        return response()->json([
            'ResultCode' => 0,
            'ResultDesc' => 'Accepted',
        ]);
    }
}
