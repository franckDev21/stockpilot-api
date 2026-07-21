<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseOrder extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'id', 'reference', 'supplier_id', 'order_date', 'expected_delivery_date',
        'status', 'product_cost_fcfa', 'freight_cost_fcfa', 'customs_cost_fcfa',
        'other_costs_fcfa', 'total_cost_fcfa', 'simulated_sale_price_per_carton_fcfa', 'notes',
    ];

    protected $casts = [
        'order_date' => 'date:Y-m-d',
        'expected_delivery_date' => 'date:Y-m-d',
        'product_cost_fcfa' => 'integer',
        'freight_cost_fcfa' => 'integer',
        'customs_cost_fcfa' => 'integer',
        'other_costs_fcfa' => 'integer',
        'total_cost_fcfa' => 'integer',
        'simulated_sale_price_per_carton_fcfa' => 'integer',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class, 'order_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class, 'order_id');
    }

    public function receptions(): HasMany
    {
        return $this->hasMany(Reception::class, 'order_id');
    }
}
