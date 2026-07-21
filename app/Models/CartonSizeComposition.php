<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartonSizeComposition extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = ['id', 'order_item_id', 'size', 'pairs_count'];

    protected $casts = ['pairs_count' => 'integer'];

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'order_item_id');
    }
}
