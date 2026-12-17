<?php

namespace App\Models;

use App\Enums\StaffRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;

    public const SESSION_FIELDS = ['mobile', 'role', 'showroom_id', 'manager_id', 'active', 'password'];

    protected $fillable = ['name', 'mobile', 'role', 'showroom_id', 'manager_id', 'active', 'password'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['role' => StaffRole::class, 'active' => 'boolean', 'password' => 'hashed'];
    }

    public function showroom(): BelongsTo
    {
        return $this->belongsTo(Showroom::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    public function teamMembers(): HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'actor_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'salesperson_id');
    }

    public function qrCodes(): HasMany
    {
        return $this->hasMany(QrCode::class, 'salesperson_id');
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'salesperson_id');
    }

    public function scopeTestDriveAssignees(Builder $query): Builder
    {
        $roles = config('udo.showroom_staff_enabled')
            ? [StaffRole::Admin, StaffRole::ShowroomStaff]
            : [StaffRole::Admin];

        return $query->where('active', true)->whereIn('role', $roles);
    }

    public function canSignIn(): bool
    {
        return $this->active && ($this->role !== StaffRole::ShowroomStaff
            || (config('udo.showroom_staff_enabled') && $this->showroom?->active));
    }

    public function auditFields(): array
    {
        return [
            'role' => $this->role->value,
            'showroom_id' => $this->showroom_id,
            'manager_id' => $this->manager_id,
            'active' => $this->active,
        ];
    }
}
