<?php

use App\Services\MpesaService;

it('normalizes every accepted phone number format', function (string $input) {
    expect((new MpesaService)->formatPhoneNumber($input))->toBe('254712345678');
})->with([
    '0712345678',
    '+254712345678',
    '254712345678',
    '712345678',
    '+254 712 345 678',
    '0712-345-678',
]);

it('rejects a phone number that cannot be normalized', function (string $input) {
    expect(fn () => (new MpesaService)->formatPhoneNumber($input))
        ->toThrow(InvalidArgumentException::class);
})->with([
    '12345',
    '',
    'not-a-phone',
    '2547123456789999',
]);

it('maps daraja result codes onto local statuses', function (string|int $code, string $expected) {
    expect((new MpesaService)->statusForResultCode($code))->toBe($expected);
})->with([
    [0, 'success'],
    ['0', 'success'],
    [1032, 'cancelled'],
    [1037, 'failed'],
    [1, 'failed'],
    [2001, 'failed'],
]);
