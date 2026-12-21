<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Direct replies can precede a lead. Keep only the delivery receipt, never the contact or message.
class ChatbotDelivery extends Model
{
    protected $fillable = ['event_hash', 'action', 'provider_id', 'status', 'error_code', 'provider_delivered_at'];

    protected function casts(): array
    {
        return ['provider_delivered_at' => 'integer'];
    }
}
