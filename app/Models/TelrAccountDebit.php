<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelrAccountDebit extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';

    public const TRIGGER_ORDER_CANCEL = 'order_cancel';
    public const TRIGGER_ORDER_REFUND = 'order_refund';
    public const TRIGGER_MANUAL_ADMIN = 'manual_admin';

    protected $table = 'telr_account_debits';

    protected $fillable = [
        'idempotency_key',
        'order_id',
        'store_id',
        'vendor_id',
        'telr_account_id',
        'amount',
        'currency',
        'notes',
        'trigger_type',
        'status',
        'credit_account_id',
        'credit_balance_after',
        'debit_balance_after',
        'error_code',
        'error_message',
        'raw_response',
        'initiated_by_admin_id',
        'debited_at',
    ];

    protected $casts = [
        'order_id' => 'integer',
        'store_id' => 'integer',
        'vendor_id' => 'integer',
        'amount' => 'float',
        'credit_balance_after' => 'float',
        'debit_balance_after' => 'float',
        'initiated_by_admin_id' => 'integer',
        'debited_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }
}
