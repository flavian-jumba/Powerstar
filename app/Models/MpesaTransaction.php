<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'merchant_request_id',
    'checkout_request_id',
    'phone_number',
    'amount',
    'account_reference',
    'transaction_desc',
    'status',
    'mpesa_receipt_number',
    'transaction_date',
    'result_code',
    'result_description',
])]
class MpesaTransaction extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'transaction_date' => 'datetime',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * Get the user that initiated the transaction.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Determine whether the transaction has already been paid for.
     */
    public function isSuccessful(): bool
    {
        return $this->status === 'success';
    }
}
