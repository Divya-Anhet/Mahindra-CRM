<?php

namespace App\Http\Controllers;

use App\Http\Requests\QrPlateScanRequest;
use App\Services\QrTokenService;
use App\Services\Vahan\VahanLookupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ExceptionInterface;

class QrPlateScanController extends Controller
{
    public function __invoke(
        QrPlateScanRequest $request,
        string $token,
        QrTokenService $tokens,
        VahanLookupService $vahanLookup,
    ): JsonResponse {
        $qrCode = $tokens->resolve($token);
        abort_if($qrCode === null, 410, 'This QR link is no longer valid.');
        $executable = config('udo.plate_ocr_executable');
        abort_unless(is_string($executable) && $executable !== '', 503, 'Plate scanning is unavailable. Enter the number manually.');

        $photoPath = $request->file('photo')->getRealPath();
        $plates = $this->runOcr($executable, $photoPath, '11');

        if ($plates === null) {
            return $this->unreadable();
        }

        // Preserve ambiguity rejection when primary sparse scan already saw multiple plate candidates.
        if (count($plates) > 1) {
            return $this->unreadable();
        }

        if ($plates === []) {
            $plates = $this->runOcr($executable, $photoPath, '6');
            if ($plates === null) {
                return $this->unreadable();
            }
        }

        if (count($plates) !== 1) {
            return $this->unreadable();
        }

        $plate = reset($plates);
        $vahan = $vahanLookup->lookupForQr($plate, $qrCode, $request->ip());

        return response()->json([
            'data' => [
                'registration_number' => $plate,
                'vahan_status' => $vahan->status,
                'vehicle' => $vahan->vehicleFields,
            ],
        ]);
    }

    /**
     * @return list<string>|null Returns null if the OCR command itself exited unsuccessfully.
     */
    private function runOcr(string $executable, string $photoPath, string $psm): ?array
    {
        try {
            $result = Process::timeout(5)->run([
                $executable,
                $photoPath,
                'stdout',
                '--psm', $psm,
                '-c', 'tessedit_char_whitelist=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
            ]);
        } catch (ExceptionInterface|ProcessTimedOutException) {
            abort(503, 'Plate scanning is unavailable. Enter the number manually.');
        }

        if (! $result->successful()) {
            return null;
        }

        $lines = preg_split('/\R/', strtoupper($result->output()), -1, PREG_SPLIT_NO_EMPTY);
        $cleaned = [];
        foreach ($lines as $line) {
            $normalized = preg_replace('/[^A-Z0-9]/', '', $line);
            if ($normalized !== '') {
                $cleaned[] = $normalized;
            }
        }

        $candidates = $cleaned;
        $lineCount = count($cleaned);
        for ($i = 0; $i < $lineCount - 1; $i++) {
            $candidates[] = $cleaned[$i].$cleaned[$i + 1];
        }
        $candidates[] = implode('', $cleaned);

        return array_values(array_unique(array_filter(
            $candidates,
            fn (string $plate): bool => preg_match('/\A(?:[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{4}|\d{2}BH\d{4}[A-Z]{1,2})\z/', $plate) === 1,
        )));
    }

    private function unreadable(): JsonResponse
    {
        return response()->json(['message' => 'A single registration number could not be read. Try a clearer photo or enter it manually.'], 422);
    }
}
