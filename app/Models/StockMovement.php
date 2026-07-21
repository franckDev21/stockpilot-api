<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    use HasUuids;

    protected $fillable = [
        'product_id', 'warehouse_id', 'size', 'quantity', 'movement_type',
        'reference_id', 'reference_type', 'unit_cost_fcfa', 'movement_date', 'notes',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_cost_fcfa' => 'integer',
        'movement_date' => 'date:Y-m-d',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
