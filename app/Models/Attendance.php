<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Attendance extends Model
{
    protected $fillable = ['salesperson_id', 'showroom_id', 'work_date', 'marked_at', 'lat', 'lng', 'distance_metres'];

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d', 'marked_at' => 'datetime', 'lat' => 'float', 'lng' => 'float', 'distance_metres' => 'integer'];
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function showroom(): BelongsTo
    {
        return $this->belongsTo(Showroom::class);
    }
}
