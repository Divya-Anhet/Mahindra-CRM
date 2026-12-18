<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaffNotification extends Model
{
    protected $fillable = ['user_id', 'lead_id', 'test_drive_id', 'type', 'subject', 'event_key', 'read_at', 'callback_phone'];

    protected $hidden = ['user_id', 'event_key', 'updated_at', 'callback_phone'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'callback_phone' => 'encrypted'];
    }
}
