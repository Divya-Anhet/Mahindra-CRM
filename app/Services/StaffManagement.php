<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffManagement
{
    public function save(User $user, array $data, ?User $actor): User
    {
        try {
            return DB::transaction(function () use ($user, $data, $actor) {
                $admins = User::where('role', StaffRole::Admin->value)
                    ->where('active', true)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id']);

                $user = $user->exists ? User::lockForUpdate()->findOrFail($user->id) : new User;
                $before = $user->exists ? $user->auditFields() : null;
                $wasAdmin = $user->role === StaffRole::Admin && $user->active;

                if (empty($data['password'])) {
                    unset($data['password']);
                }
                $user->fill($data);

                if ($wasAdmin && $admins->count() === 1 && ($user->role !== StaffRole::Admin || ! $user->active)) {
                    throw ValidationException::withMessages(['role' => 'At least one active administrator is required.']);
                }

                if ($actor === null && $admins->isNotEmpty()) {
                    throw ValidationException::withMessages(['role' => 'An administrator already exists.']);
                }

                if ($user->role === StaffRole::ShowroomStaff && $user->showroom_id === null) {
                    throw ValidationException::withMessages(['showroom_id' => 'Assign showroom staff to a showroom.']);
                }

                $revokeSessions = $user->exists && $user->isDirty(User::SESSION_FIELDS);
                $after = $user->auditFields();

                foreach (['name', 'mobile', 'password'] as $field) {
                    if ($user->isDirty($field)) {
                        $after[$field.'_changed'] = true;
                    }
                }

                $user->save();

                if ($revokeSessions) {
                    $user->tokens()->delete();
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }

                AuditLog::record($actor, $user, $before, $after);

                return $user;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['mobile' => 'That mobile number is already assigned.']);
        }
    }
}
