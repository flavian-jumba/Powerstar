<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

class MpesaService
{
    /**
     * Placeholder written over sensitive values before they reach the log.
     */
    private const REDACTED = '***REDACTED***';

    /**
     * Retrieve a Daraja OAuth access token, reusing the cached one when possible.
     *
     * Safaricom tokens are valid for 3599 seconds. We deliberately cache for
     * less so a token is never presented on the edge of its expiry window.
     *
     * @throws RuntimeException When Daraja does not return an access token.
     */
    public function generateAccessToken(): string
    {
        return Cache::remember(
            config('mpesa.token_cache_key'),
            config('mpesa.token_cache_ttl'),
            function (): string {
                $url = $this->url('/oauth/v1/generate?grant_type=client_credentials');

                Log::info('M-Pesa access token requested', ['url' => $url]);

                $response = Http::withBasicAuth(
                    (string) config('mpesa.consumer_key'),
                    (string) config('mpesa.consumer_secret'),
                )->timeout($this->timeout())->get($url);

                $body = $response->json() ?? [];

                Log::info('M-Pesa access token response', [
                    'status' => $response->status(),
                    'body' => $this->redact($body),
                ]);

                if ($response->failed() || empty($body['access_token'])) {
                    throw new RuntimeException(sprintf(
                        'Unable to generate M-Pesa access token. HTTP %d: %s',
                        $response->status(),
                        $body['error_description'] ?? $response->body(),
                    ));
                }

                return (string) $body['access_token'];
            },
        );
    }

    /**
     * Normalize any local Kenyan mobile format into Daraja's 2547XXXXXXXX form.
     *
     * Accepts 0712345678, +254712345678, 254712345678 and 712345678.
     *
     * @throws InvalidArgumentException When the number cannot be normalized.
     */
    public function formatPhoneNumber(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        $formatted = match (true) {
            str_starts_with($digits, '254') => $digits,
            str_starts_with($digits, '0') => '254'.substr($digits, 1),
            strlen($digits) === 9 => '254'.$digits,
            default => $digits,
        };

        if (strlen($formatted) !== 12 || ! str_starts_with($formatted, '254')) {
            throw new InvalidArgumentException(
                "Invalid phone number [{$phone}]. Expected a Kenyan mobile number such as 0712345678.",
            );
        }

        return $formatted;
    }

    /**
     * Initiate a Lipa na M-Pesa Online (STK Push) request.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException When Daraja rejects the request.
     */
    public function stkPush(
        string $phone,
        float|int $amount,
        string $accountReference,
        string $description,
    ): array {
        $formattedPhone = $this->formatPhoneNumber($phone);
        $timestamp = now()->format('YmdHis');
        $shortcode = (string) config('mpesa.shortcode');

        $payload = [
            'BusinessShortCode' => $shortcode,
            'Password' => $this->password($timestamp),
            'Timestamp' => $timestamp,
            'TransactionType' => 'CustomerPayBillOnline',
            // Daraja rejects decimal amounts outright, so send whole shillings.
            'Amount' => (int) $amount,
            'PartyA' => $formattedPhone,
            'PartyB' => $shortcode,
            'PhoneNumber' => $formattedPhone,
            'CallBackURL' => config('mpesa.callback_url'),
            'AccountReference' => mb_substr($accountReference, 0, 12),
            'TransactionDesc' => $description,
        ];

        return $this->post('/mpesa/stkpush/v1/processrequest', $payload, 'STK push');
    }

    /**
     * Query the current status of a previously initiated STK push.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException When Daraja rejects the request.
     */
    public function stkQuery(string $checkoutRequestId): array
    {
        $timestamp = now()->format('YmdHis');

        $payload = [
            'BusinessShortCode' => (string) config('mpesa.shortcode'),
            'Password' => $this->password($timestamp),
            'Timestamp' => $timestamp,
            'CheckoutRequestID' => $checkoutRequestId,
        ];

        return $this->post('/mpesa/stkpushquery/v1/query', $payload, 'STK query');
    }

    /**
     * Map a Daraja result code onto a local transaction status.
     *
     * 1032 is raised when the subscriber cancels the prompt, and 1037 when the
     * prompt times out or the handset cannot be reached.
     */
    public function statusForResultCode(int|string $resultCode): string
    {
        return match ((string) $resultCode) {
            '0' => 'success',
            '1032' => 'cancelled',
            default => 'failed',
        };
    }

    /**
     * Send an authenticated POST request to Daraja and return the decoded body.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws RuntimeException When the request fails.
     */
    private function post(string $path, array $payload, string $context): array
    {
        $url = $this->url($path);

        Log::info("M-Pesa {$context} request", [
            'url' => $url,
            'payload' => $this->redact($payload),
        ]);

        $response = Http::withToken($this->generateAccessToken())
            ->timeout($this->timeout())
            ->post($url, $payload);

        $body = $response->json() ?? [];

        Log::info("M-Pesa {$context} response", [
            'status' => $response->status(),
            'body' => $this->redact($body),
        ]);

        if ($response->failed()) {
            throw new RuntimeException(sprintf(
                'M-Pesa %s failed. HTTP %d: %s',
                $context,
                $response->status(),
                $body['errorMessage'] ?? $response->body(),
            ));
        }

        return $body;
    }

    /**
     * Build the base64 encoded request password for the given timestamp.
     */
    private function password(string $timestamp): string
    {
        return base64_encode(
            config('mpesa.shortcode').config('mpesa.passkey').$timestamp,
        );
    }

    /**
     * Resolve an absolute Daraja URL for the given path.
     */
    private function url(string $path): string
    {
        return rtrim((string) config('mpesa.base_url'), '/').$path;
    }

    /**
     * Resolve the outbound HTTP timeout in seconds.
     */
    private function timeout(): int
    {
        return (int) config('mpesa.timeout', 30);
    }

    /**
     * Strip credentials and tokens out of a payload destined for the log.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function redact(array $data): array
    {
        foreach (['Password', 'access_token', 'SecurityCredential'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = self::REDACTED;
            }
        }

        return $data;
    }
}
