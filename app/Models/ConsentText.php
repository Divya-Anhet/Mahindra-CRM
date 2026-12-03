<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConsentText extends Model
{
    protected $fillable = ['version', 'purpose', 'controller_name', 'body', 'active'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (ConsentText $consentText): void {
            $immutable = ['version', 'purpose', 'controller_name', 'body'];

            if ($consentText->isDirty($immutable) && $consentText->consents()->exists()) {
                throw new DomainException('Consent text versions referenced by consent records are immutable; create a new version instead.');
            }
        });

        static::deleting(function (ConsentText $consentText): void {
            if ($consentText->consents()->exists()) {
                throw new DomainException('Consent text versions referenced by consent records cannot be deleted.');
            }
        });
    }

    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class, 'consent_text_id');
    }
}
