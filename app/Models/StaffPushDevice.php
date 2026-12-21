<?php

namespace App\Models;

use App\Enums\StaffRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken;

class StaffPushDevice extends Model
{
    protected $fillable = ['personal_access_token_id', 'installation_hash', 'installation_id', 'language'];

    protected $hidden = ['installation_hash', 'installation_id'];

    protected function casts(): array
    {
        return ['installation_id' => 'encrypted'];
    }

    public function accessToken(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'personal_access_token_id');
    }

    public function scopeForSalesperson(Builder $query, int $userId): Builder
    {
        return $query->whereHas('accessToken', fn (Builder $token) => $token
            ->where(fn (Builder $expiry) => $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereHasMorph('tokenable', [User::class], fn (Builder $user) => $user
                ->whereKey($userId)
                ->where('role', StaffRole::Salesperson)
                ->where('active', true)));
    }
}
