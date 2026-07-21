<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'id', 'reference', 'name', 'brand', 'category', 'description',
        'image_data', 'pairs_per_carton', 'alert_threshold', 'selling_price_per_carton',
    ];

    protected $casts = [
        'pairs_per_carton' => 'integer',
        'alert_threshold' => 'integer',
        'selling_price_per_carton' => 'integer',
    ];

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function purchaseOrderItems(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }
}
