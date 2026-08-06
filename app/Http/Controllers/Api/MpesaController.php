<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MpesaTransaction;
use App\Services\MpesaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class MpesaController extends Controller
{
    public function __construct(private readonly MpesaService $mpesa) {}

    /**
     * Initiate an STK push against the customer's handset.
     */
    public function stkPush(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:1'],
            'account_reference' => ['nullable', 'string', 'max:12'],
        ]);

        $accountReference = $validated['account_reference'] ?? 'PowerStar';
        $description = 'Payment for '.$accountReference;

        try {
            $response = $this->mpesa->stkPush(
                $validated['phone'],
                $validated['amount'],
                $accountReference,
                $description,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            Log::error('M-Pesa STK push failed', [
                'message' => $e->getMessage(),
                'phone' => $validated['phone'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to initiate payment. Please try again.',
            ], 500);
        }

        // Daraja acknowledges an accepted push with ResponseCode "0".
        if (($response['ResponseCode'] ?? null) !== '0') {
            return response()->json([
                'success' => false,
                'message' => $response['ResponseDescription']
                    ?? $response['errorMessage']
                    ?? 'M-Pesa rejected the request.',
            ], 422);
        }

        $transaction = MpesaTransaction::create([
            'user_id' => $request->user()?->id,
            'merchant_request_id' => $response['MerchantRequestID'] ?? null,
            'checkout_request_id' => $response['CheckoutRequestID'] ?? null,
            'phone_number' => $this->mpesa->formatPhoneNumber($validated['phone']),
            'amount' => $validated['amount'],
            'account_reference' => $accountReference,
            'transaction_desc' => $description,
            'status' => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'message' => $response['CustomerMessage']
                ?? 'STK push sent. Enter your M-Pesa PIN to complete the payment.',
            'checkout_request_id' => $transaction->checkout_request_id,
            'transaction_id' => $transaction->id,
        ]);
    }

    /**
     * Read the locally stored status of a transaction.
     *
     * This is the endpoint the browser polls, so it deliberately never calls
     * Daraja. It only reports what the callback has already written.
     */
    public function status(string $checkoutRequestId): JsonResponse
    {
        $transaction = MpesaTransaction::where('checkout_request_id', $checkoutRequestId)->first();

        if (! $transaction) {
            return response()->json([
                'message' => 'Transaction not found.',
            ], 404);
        }

        return response()->json([
            'status' => $transaction->status,
            'mpesa_receipt_number' => $transaction->mpesa_receipt_number,
            'amount' => $transaction->amount,
            'phone_number' => $transaction->phone_number,
            'result_description' => $transaction->result_description,
            'updated_at' => $transaction->updated_at,
        ]);
    }

    /**
     * Query Daraja for the status of a push and reconcile the local record.
     */
    public function stkQuery(string $checkoutRequestId): JsonResponse
    {
        $transaction = MpesaTransaction::where('checkout_request_id', $checkoutRequestId)->first();

        try {
            $response = $this->mpesa->stkQuery($checkoutRequestId);
        } catch (Throwable $e) {
            Log::error('M-Pesa STK query failed', [
                'message' => $e->getMessage(),
                'checkout_request_id' => $checkoutRequestId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to query payment status.',
                'status' => $transaction?->status,
            ], 500);
        }

        $resultCode = $response['ResultCode'] ?? null;

        // A returned ResultCode is terminal; a still-pending push instead
        // responds with an errorCode of 500.001.1001.
        if ($transaction && $resultCode !== null && ! $transaction->isSuccessful()) {
            $transaction->update([
                'status' => $this->mpesa->statusForResultCode($resultCode),
                'result_code' => (string) $resultCode,
                'result_description' => $response['ResultDesc'] ?? null,
            ]);
        }

        return response()->json([
            'success' => true,
            'status' => $transaction?->fresh()?->status,
            'result_code' => $resultCode,
            'result_description' => $response['ResultDesc'] ?? null,
            'checkout_request_id' => $checkoutRequestId,
        ]);
    }
}
