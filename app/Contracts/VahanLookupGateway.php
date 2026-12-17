<?php

namespace App\Contracts;

use App\Services\Vahan\VahanLookupResult;

interface VahanLookupGateway
{
    public function lookup(string $registrationNumber, int $timeoutSeconds): VahanLookupResult;
}
