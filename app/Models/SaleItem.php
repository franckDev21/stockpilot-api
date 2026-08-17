<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SaleItem extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'id', 'sale_id', 'product_id', 'size', 'quantity', 'unit_price_fcfa',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price_fcfa' => 'integer',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
