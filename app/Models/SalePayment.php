<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalePayment extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['id', 'sale_id', 'amount_fcfa', 'payment_date', 'notes'];

    protected $casts = [
        'amount_fcfa' => 'integer',
        'payment_date' => 'date:Y-m-d',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
