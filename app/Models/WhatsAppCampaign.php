<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppCampaign extends Model
{
    protected $table = 'whatsapp_campaigns';

    protected $fillable = ['submission_key', 'created_by', 'body', 'attachment_path', 'attachment_type'];

    protected $hidden = ['body', 'attachment_path'];

    protected function casts(): array
    {
        return ['body' => 'encrypted'];
    }
}
