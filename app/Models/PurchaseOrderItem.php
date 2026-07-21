<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrderItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'id', 'order_id', 'product_id', 'cartons_ordered', 'pairs_per_carton',
        'unit_cost_per_carton_fcfa', 'notes',
    ];

    protected $casts = [
        'cartons_ordered' => 'integer',
        'pairs_per_carton' => 'integer',
        'unit_cost_per_carton_fcfa' => 'integer',
    ];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function sizeCompositions(): HasMany
    {
        return $this->hasMany(CartonSizeComposition::class, 'order_item_id');
    }
}
