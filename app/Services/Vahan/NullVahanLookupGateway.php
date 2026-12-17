<?php

namespace App\Services\Vahan;

use App\Contracts\VahanLookupGateway;

class NullVahanLookupGateway implements VahanLookupGateway
{
    public function lookup(string $registrationNumber, int $timeoutSeconds): VahanLookupResult
    {
        return VahanLookupResult::disabled();
    }
}
