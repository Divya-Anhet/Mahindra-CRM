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

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin / manager',
            self::Salesperson => 'Salesperson',
            self::ShowroomStaff => 'Showroom staff',
        };
    }
}
