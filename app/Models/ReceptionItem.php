<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceptionItem extends Model
{
    use HasUuids;

    protected $fillable = ['id', 'reception_id', 'order_item_id', 'cartons_received'];

    protected $casts = ['cartons_received' => 'integer'];

    public function reception(): BelongsTo
    {
        return $this->belongsTo(Reception::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'order_item_id');
    }
}
