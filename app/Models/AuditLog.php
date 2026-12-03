<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['actor_id', 'action', 'record_type', 'record_id', 'before_json', 'after_json', 'ip'];

    protected function casts(): array
    {
        return ['before_json' => 'array', 'after_json' => 'array'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public static function record(?User $actor, Model $record, ?array $before, array $after, ?string $ip = null, ?string $action = null): void
    {
        if ($before === $after && $action === null) {
            return;
        }

        if ($ip === null && app()->bound('request') && (! app()->runningInConsole() || request()->route() !== null)) {
            $ip = request()->ip();
        }

        self::create([
            'actor_id' => $actor?->id,
            'action' => $action ?? ($before === null ? 'created' : 'updated'),
            'record_type' => $record->getTable(),
            'record_id' => $record->getKey(),
            'before_json' => $before,
            'after_json' => $after,
            'ip' => $ip,
        ]);
    }
}
