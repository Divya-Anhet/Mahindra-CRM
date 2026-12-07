<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffNotification extends Model
{
    protected $fillable = ['user_id', 'lead_id', 'test_drive_id', 'type', 'subject', 'event_key', 'read_at'];

    protected $hidden = ['user_id', 'event_key', 'updated_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }
}
