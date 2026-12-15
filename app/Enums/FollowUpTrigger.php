<?php

namespace App\Enums;

enum FollowUpTrigger: string
{
    case NewLead = 'new_lead';
    case PurchaseInterest = 'purchase_interest';
    case TestDriveRequested = 'test_drive_requested';
    case Exchange = 'exchange';
    case Finance = 'finance';

    public function subject(): string
    {
        return match ($this) {
            self::NewLead => 'Follow up on new enquiry',
            self::PurchaseInterest => 'Follow up on purchase interest',
            self::TestDriveRequested => 'Arrange requested test drive',
            self::Exchange => 'Follow up on exchange enquiry',
            self::Finance => 'Follow up on finance request',
        };
    }
}
