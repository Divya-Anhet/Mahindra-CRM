<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerImport extends Model
{
    protected $attributes = ['status' => 'review'];

    protected $fillable = ['file_name', 'status', 'summary', 'uploaded_by', 'finished_at'];

    protected function casts(): array
    {
        return ['summary' => 'array', 'finished_at' => 'datetime'];
    }

    public function rows(): HasMany
    {
        return $this->hasMany(CustomerImportRow::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
