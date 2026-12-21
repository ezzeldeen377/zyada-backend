<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelrVendorPayout extends Model
{
    public const STATUS_RECEIVED = 'received';
    public const STATUS_VERIFIED_DEDUCTED = 'verified_and_deducted';
    public const STATUS_MISMATCH_FLAGGED = 'mismatch_flagged';
    public const STATUS_FAILED = 'failed';

    protected $table = 'telr_vendor_payouts';

    protected $fillable = [
        'telr_payout_id',
        'store_id',
        'vendor_id',
        'telr_account_id',
        'webhook_amount',
        'verified_amount',
        'currency',
        'status',
        'mismatch_reason',
        'telr_payout_date',
        'verified_transaction_refs',
        'withdraw_request_id',
        'raw_webhook_payload',
        'raw_api_verification_payload',
        'deducted_at',
    ];

    protected $casts = [
        'store_id' => 'integer',
        'vendor_id' => 'integer',
        'webhook_amount' => 'float',
        'verified_amount' => 'float',
        'telr_payout_date' => 'datetime',
        'verified_transaction_refs' => 'array',
        'withdraw_request_id' => 'integer',
        'deducted_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function withdrawRequest(): BelongsTo
    {
        return $this->belongsTo(WithdrawRequest::class, 'withdraw_request_id');
    }
}
