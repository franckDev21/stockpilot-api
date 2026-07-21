<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Warehouse extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'id', 'name', 'type', 'address', 'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
    ];

    public function receptions(): HasMany
    {
        return $this->hasMany(Reception::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
