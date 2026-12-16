<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppCampaign extends Model
{
    protected $table = 'whatsapp_campaigns';

    protected $fillable = ['submission_key', 'created_by', 'body', 'attachment_path', 'attachment_type'];

    protected $hidden = ['body', 'attachment_path'];

    protected function casts(): array
    {
        return ['body' => 'encrypted'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachmentLabel(): ?string
    {
        return match ($this->attachment_type) {
            'pdf' => 'PDF attachment',
            'image' => 'Image attachment',
            default => null,
        };
    }
}
