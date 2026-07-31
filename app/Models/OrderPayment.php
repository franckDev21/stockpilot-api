<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderPayment extends Model
{
    use HasUuids;

    protected $fillable = ['id', 'order_id', 'amount_fcfa', 'payment_date', 'type', 'notes', 'payment_group_id'];

    protected $casts = [
        'amount_fcfa' => 'integer',
        'payment_date' => 'date:Y-m-d',
    ];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'order_id');
    }
}
