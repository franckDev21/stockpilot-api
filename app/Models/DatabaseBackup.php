<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DatabaseBackup extends Model
{
    use HasUuids;

    protected $fillable = [
        'id', 'poste_label', 'stored_path', 'original_name',
        'size_bytes', 'sha256', 'app_version', 'user_id',
    ];

    protected $casts = ['size_bytes' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
