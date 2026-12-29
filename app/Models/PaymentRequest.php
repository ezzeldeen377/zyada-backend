<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\HasUuid;

class PaymentRequest extends Model
{
    use HasUuid;
    use HasFactory;

    protected $table = 'payment_requests';

    protected $fillable = [
        'transaction_id',
        'telr_split_id',
        'telr_split_platform_amount',
        'telr_split_vendor_amount',
        'telr_split_payload',
    ];

    protected $casts = [
        'telr_split_platform_amount' => 'float',
        'telr_split_vendor_amount' => 'float',
        'telr_split_payload' => 'array',
    ];
}
