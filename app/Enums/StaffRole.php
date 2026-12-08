<?php

namespace App\Enums;

enum StaffRole: string
{
    case Admin = 'admin';
    case Salesperson = 'salesperson';
    case ShowroomStaff = 'showroom_staff';

    public static function assignable(): array
    {
        return config('udo.showroom_staff_enabled')
            ? self::cases()
            : [self::Admin, self::Salesperson];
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
            self::Salesperson => 'Salesperson',
            self::ShowroomStaff => 'Showroom staff',
        };
    }
}
