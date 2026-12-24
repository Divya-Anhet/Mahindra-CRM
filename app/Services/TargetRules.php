<?php

namespace App\Services;

use App\Enums\TargetRuleGroup;
use App\Models\AuditLog;
use App\Models\TargetRule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Resolves the target or rule in force on a business date, and records changes with their start dates.
 */
class TargetRules
{
    /** @var Collection<int, TargetRule>|null */
    private ?Collection $rows = null;

    /**
     * The value for a salesperson on a date. An override wins over the value for everyone.
     */
    public function value(string $key, ?int $salespersonId = null, ?CarbonInterface $on = null): mixed
    {
        $override = $salespersonId === null ? null : $this->saved($key, $salespersonId, $on);

        return $override ?? $this->saved($key, TargetRule::EVERYONE, $on);
    }

    /**
     * The value saved for one scope only, without falling back to the value for everyone.
     */
    public function saved(string $key, int $scopeId, ?CarbonInterface $on = null): mixed
    {
        $date = $this->businessDate($on);

        return $this->rows()
            ->filter(fn (TargetRule $rule): bool => $rule->key === $key && $rule->scope_id === $scopeId
                && $rule->effective_from->toDateString() <= $date)
            ->last()?->value;
    }

    /**
     * @return Collection<int, TargetRule>
     */
    public function scheduled(string $key, int $scopeId): Collection
    {
        $today = $this->businessDate();

        return $this->rows()->filter(fn (TargetRule $rule): bool => $rule->key === $key && $rule->scope_id === $scopeId
            && $rule->effective_from->toDateString() > $today)->values();
    }

    /**
     * The earliest date a change to this group may start.
     */
    public function earliestStart(TargetRuleGroup $group, ?User $salesperson = null): CarbonImmutable
    {
        $today = CarbonImmutable::today($this->timezone());
        if (! $group->startsMonthly()) {
            return $today;
        }

        $month = $today->startOfMonth();
        $scopes = [TargetRule::EVERYONE, $salesperson?->id ?? TargetRule::EVERYONE];
        $inForce = $this->rows()->contains(fn (TargetRule $rule): bool => array_key_exists($rule->key, $group->fields())
            && in_array($rule->scope_id, $scopes, true)
            && $rule->effective_from->toDateString() <= $month->toDateString());

        // First-time setup may cover the current month. Later changes never alter it.
        return $inForce ? $month->addMonth() : $month;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return int The number of values changed
     */
    public function save(TargetRuleGroup $group, array $input, CarbonImmutable $startsOn, ?User $salesperson, User $actor): int
    {
        try {
            return DB::transaction(function () use ($group, $input, $startsOn, $salesperson, $actor): int {
                // Serializes changes so two admins cannot both use the first-time setup month.
                User::whereKey($salesperson?->id ?? $actor->id)->lockForUpdate()->first();
                TargetRule::whereIn('key', array_keys($group->fields()))->lockForUpdate()->get();
                $this->rows = null;

                $scopeId = $salesperson?->id ?? TargetRule::EVERYONE;
                $changes = [];
                foreach (array_intersect_key($input, $group->fields()) as $key => $value) {
                    $value = $group->normalize($key, $value);
                    $before = $this->saved($key, $scopeId, $startsOn);
                    if ($value !== $before) {
                        $changes[$key] = [$before, $value];
                    }
                }
                if ($changes === []) {
                    return 0;
                }

                $earliest = $this->earliestStart($group, $salesperson);
                if ($startsOn->toDateString() < $earliest->toDateString()) {
                    throw ValidationException::withMessages([
                        'starts_on' => 'This change can start from '.$earliest->format('F Y').'. Values already in force this month stay the same.',
                    ]);
                }

                foreach ($changes as $key => [$before, $value]) {
                    $rule = TargetRule::updateOrCreate(
                        ['key' => $key, 'scope_id' => $scopeId, 'effective_from' => $startsOn->toDateString()],
                        ['salesperson_id' => $salesperson?->id, 'value' => $value, 'updated_by' => $actor->id],
                    );
                    AuditLog::record($actor, $rule, ['value' => $before], [
                        'key' => $key,
                        'salesperson_id' => $salesperson?->id,
                        'effective_from' => $startsOn->toDateString(),
                        'value' => $value,
                    ], action: 'target_rule.saved');
                }

                return count($changes);
            }, 3);
        } finally {
            $this->rows = null;
        }
    }

    /**
     * @return Collection<int, TargetRule>
     */
    private function rows(): Collection
    {
        return $this->rows ??= TargetRule::orderBy('effective_from')->orderBy('id')->get();
    }

    private function businessDate(?CarbonInterface $on = null): string
    {
        return CarbonImmutable::instance($on ?? now())->setTimezone($this->timezone())->toDateString();
    }

    private function timezone(): string
    {
        return (string) config('udo.display_timezone', 'Asia/Kolkata');
    }
}
