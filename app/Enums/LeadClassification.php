<?php

namespace App\Enums;

enum LeadClassification: string
{
    case Enquiry = 'E';
    case TestDrive = 'T';
    case Booked = 'B';
    case Retail = 'R';

    public function label(): string
    {
        return match ($this) {
            self::Enquiry => 'Enquiry',
            self::TestDrive => 'Test Drive',
            self::Booked => 'Booked',
            self::Retail => 'Retail',
        };
    }
}
