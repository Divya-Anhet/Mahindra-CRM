<?php

namespace App\Enums;

enum LeadClassification: string
{
    case Enquiry = 'E';
    case TestDrive = 'T';
    case Booked = 'B';
    case Retail = 'R';

    public function canManuallyTransitionTo(self $target): bool
    {
        $stages = self::cases();

        return array_search($target, $stages, true) >= array_search($this, $stages, true)
            || in_array("{$this->value}:{$target->value}", config('udo.classification_backward_transitions', []), true);
    }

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
