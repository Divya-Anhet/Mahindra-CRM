<?php

namespace App\Http\Controllers;

use App\Http\Requests\QrPlateScanRequest;
use App\Services\QrTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ExceptionInterface;

class QrPlateScanController extends Controller
{
    public function __invoke(QrPlateScanRequest $request, string $token, QrTokenService $tokens): JsonResponse
    {
        abort_if($tokens->resolve($token) === null, 410, 'This QR link is no longer valid.');
        $executable = config('udo.plate_ocr_executable');
        abort_unless(is_string($executable) && $executable !== '', 503, 'Plate scanning is unavailable. Enter the number manually.');

        try {
            $result = Process::timeout(10)->run([
                $executable,
                $request->file('photo')->getRealPath(),
                'stdout',
                '--psm', '11',
                '-c', 'tessedit_char_whitelist=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
            ]);
        } catch (ExceptionInterface|ProcessTimedOutException) {
            abort(503, 'Plate scanning is unavailable. Enter the number manually.');
        }

        $lines = preg_split('/\R/', strtoupper($result->output()), -1, PREG_SPLIT_NO_EMPTY);
        $candidates = [];
        foreach ($lines as $line) {
            $candidates[] = preg_replace('/[^A-Z0-9]/', '', $line);
        }
        $candidates[] = implode('', $candidates);

        $plates = array_unique(array_filter($candidates, fn (string $plate): bool => preg_match(
            '/\A(?:[A-Z]{2}\d{1,2}[A-Z]{0,3}\d{4}|\d{2}BH\d{4}[A-Z]{1,2})\z/', $plate
        ) === 1));
        if (! $result->successful() || count($plates) !== 1) {
            return response()->json(['message' => 'A single registration number could not be read. Try a clearer photo or enter it manually.'], 422);
        }

        return response()->json(['data' => ['registration_number' => reset($plates)]]);
    }
}
