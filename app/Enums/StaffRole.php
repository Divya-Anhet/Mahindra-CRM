<?php

namespace App\Enums;

enum StaffRole: string
{
    case Admin = 'admin';
    case Manager = 'manager';
    case Salesperson = 'salesperson';
    case ShowroomStaff = 'showroom_staff';

    public static function assignable(): array
    {
        $roles = [self::Admin, self::Manager, self::Salesperson];
        if (config('udo.showroom_staff_enabled')) {
            $roles[] = self::ShowroomStaff;
        }

        return $roles;
    }

    public function supportsMobileSignIn(): bool
    {
        return $this === self::Salesperson;
    }

    public function supportsWebSignIn(): bool
    {
        return $this !== self::Salesperson;
    }

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Manager => 'Manager',
            self::Salesperson => 'Salesperson',
            self::ShowroomStaff => 'Showroom staff',
        };
    }
}
