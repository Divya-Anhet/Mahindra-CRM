<?php

namespace App\Enums;

enum LeadStatus: string
{
    case New = 'new';
    case WhatsappSent = 'whatsapp_sent';
    case ModelSelected = 'model_selected';
    case CatalogSent = 'catalog_sent';
    case TestDriveDeclined = 'test_drive_declined';
    case TestDriveRequested = 'test_drive_requested';
    case TestDriveScheduled = 'test_drive_scheduled';
    case TestDriveCompleted = 'test_drive_completed';
    case NoShow = 'no_show';
    case Purchased = 'purchased';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::WhatsappSent => 'WhatsApp sent',
            self::ModelSelected => 'Model selected',
            self::CatalogSent => 'Catalog sent',
            self::TestDriveDeclined => 'Test drive declined',
            self::TestDriveRequested => 'Test drive requested',
            self::TestDriveScheduled => 'Test drive scheduled',
            self::TestDriveCompleted => 'Test drive completed',
            self::NoShow => 'No show',
            self::Purchased => 'Purchased',
            self::Lost => 'Lost',
        };
    }
}
