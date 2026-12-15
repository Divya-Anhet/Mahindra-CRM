<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppFollowUpTask extends Model
{
    protected $table = 'whatsapp_follow_up_tasks';

    protected $fillable = ['lead_id', 'assigned_staff_id', 'purpose', 'status', 'journey_scope'];
}
