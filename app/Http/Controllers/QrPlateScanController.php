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
    private const MAX_WORKING_DIMENSION = 2200;

    private const MIN_ENHANCE_DIMENSION = 120;

    private const MAX_GD_PIXELS = 25_000_000;

    private const TOTAL_OCR_BUDGET_SECONDS = 10.0;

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

        $uploadedPath = $request->file('photo')->getRealPath();
        $tempFiles = [];
        $deadline = microtime(true) + self::TOTAL_OCR_BUDGET_SECONDS;

        try {
            [$scanPath, $orientedTemp] = $this->prepareWorkingImage($uploadedPath);
            if ($orientedTemp !== null) {
                $tempFiles[] = $orientedTemp;
            }

            $plates = $this->runOcrPasses($executable, $scanPath, $deadline);

            if ($plates === [] && ($deadline - microtime(true)) > 1.0) {
                $enhancedTemp = $this->createContrastImage($scanPath);
                if ($enhancedTemp !== null) {
                    $tempFiles[] = $enhancedTemp;
                    $plates = $this->runOcrPasses($executable, $enhancedTemp, $deadline);
                }
            }

            if ($plates === null || count($plates) !== 1) {
                return $this->unreadable();
            }

            $plate = reset($plates);
            $vahan = $vahanLookup->lookupForQr($plate, $qrCode, $request->ip(), $request->boolean('vehicle_lookup_consent'));

            return response()->json([
                'data' => [
                    'registration_number' => $plate,
                    'vahan_status' => $vahan->status,
                    'vehicle' => $vahan->vehicleFields,
                ],
            ]);
        } finally {
            foreach ($tempFiles as $tempFile) {
                @unlink($tempFile);
            }
        }
    }

    /**
     * Run sparse text (--psm 11) followed by uniform block (--psm 6) fallback while preserving ambiguity rejection.
     *
     * @return list<string>|null
     */
    private function runOcrPasses(string $executable, string $imagePath, float $deadline): ?array
    {
        $plates = $this->runOcr($executable, $imagePath, '11', $deadline);

        if ($plates === null) {
            return null;
        }

        // Preserve ambiguity rejection when primary sparse scan already saw multiple plate candidates.
        if (count($plates) > 1) {
            return $plates;
        }

        if ($plates === [] && ($deadline - microtime(true)) > 1.0) {
            $plates = $this->runOcr($executable, $imagePath, '6', $deadline);
        }

        return $plates;
    }

    /**
     * Correct EXIF camera orientation and downscale oversized camera images when GD is available.
     *
     * @return array{0: string, 1: string|null}
     */
    private function prepareWorkingImage(string $photoPath): array
    {
        if (! extension_loaded('gd')) {
            return [$photoPath, null];
        }

        $info = @getimagesize($photoPath);
        if ($info === false) {
            return [$photoPath, null];
        }

        [$width, $height] = $info;
        if ($width <= 0 || $height <= 0 || ($width * $height) > self::MAX_GD_PIXELS) {
            return [$photoPath, null];
        }

        $orientation = $this->readExifOrientation($photoPath, (int) $info[2]);
        $needsRotation = in_array($orientation, [3, 6, 8], true);
        $needsResize = $width > self::MAX_WORKING_DIMENSION || $height > self::MAX_WORKING_DIMENSION;

        if (! $needsRotation && ! $needsResize) {
            return [$photoPath, null];
        }

        $bytes = @file_get_contents($photoPath);
        $image = $bytes === false ? false : @imagecreatefromstring($bytes);
        unset($bytes);
        if ($image === false) {
            return [$photoPath, null];
        }

        try {
            // Downscale before rotating so EXIF rotation never duplicates a full camera bitmap in memory.
            if ($needsResize) {
                $scale = min(self::MAX_WORKING_DIMENSION / $width, self::MAX_WORKING_DIMENSION / $height);
                $targetW = max(1, (int) round($width * $scale));
                $targetH = max(1, (int) round($height * $scale));
                $resized = imagecreatetruecolor($targetW, $targetH);
                $white = imagecolorallocate($resized, 255, 255, 255);
                imagefill($resized, 0, 0, $white);
                imagecopyresampled($resized, $image, 0, 0, 0, 0, $targetW, $targetH, $width, $height);
                imagedestroy($image);
                $image = $resized;
            }

            if ($needsRotation) {
                $angle = match ($orientation) {
                    3 => 180,
                    6 => 270,
                    8 => 90,
                };
                $white = imagecolorallocate($image, 255, 255, 255);
                $rotated = @imagerotate($image, $angle, $white === false ? 0 : $white);
                if ($rotated !== false) {
                    imagedestroy($image);
                    $image = $rotated;
                }
            }

            $tempPath = $this->writeTempPng($image);

            return $tempPath !== null ? [$tempPath, $tempPath] : [$photoPath, null];
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * Build a grayscale contrast-enhanced PNG fallback for natural lighting/yellow plates when raw OCR finds nothing.
     */
    private function createContrastImage(string $photoPath): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $info = @getimagesize($photoPath);
        if ($info === false || $info[0] < self::MIN_ENHANCE_DIMENSION || $info[1] < self::MIN_ENHANCE_DIMENSION) {
            return null;
        }
        if (($info[0] * $info[1]) > self::MAX_GD_PIXELS) {
            return null;
        }

        $bytes = @file_get_contents($photoPath);
        $image = $bytes === false ? false : @imagecreatefromstring($bytes);
        unset($bytes);
        if ($image === false) {
            return null;
        }

        try {
            imagefilter($image, IMG_FILTER_GRAYSCALE);
            imagefilter($image, IMG_FILTER_CONTRAST, -25);

            return $this->writeTempPng($image);
        } finally {
            imagedestroy($image);
        }
    }

    private function readExifOrientation(string $photoPath, int $imageType): int
    {
        if ($imageType !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($photoPath);

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    private function writeTempPng(\GdImage $image): ?string
    {
        $base = tempnam(sys_get_temp_dir(), 'udo_ocr_');
        if ($base === false) {
            return null;
        }

        $pngPath = $base.'.png';
        @unlink($base);

        if (! @imagepng($image, $pngPath, 6)) {
            @unlink($pngPath);

            return null;
        }

        return $pngPath;
    }

    /**
     * @return list<string>|null Returns null if the OCR command itself exited unsuccessfully.
     */
    private function runOcr(string $executable, string $photoPath, string $psm, float $deadline): ?array
    {
        $remaining = (int) ceil($deadline - microtime(true));
        if ($remaining <= 0) {
            return [];
        }

        try {
            $result = Process::timeout(min(5, $remaining))->run([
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

        $candidates = [];
        $pushCandidate = static function (string $value) use (&$candidates): void {
            $candidates[] = $value;
            if (str_starts_with($value, 'IND') && strlen($value) > 9) {
                $candidates[] = substr($value, 3);
            }
        };

        $lineCount = count($cleaned);
        foreach ($cleaned as $i => $line) {
            $pushCandidate($line);
            if ($i < $lineCount - 1) {
                $pushCandidate($line.$cleaned[$i + 1]);
            }
        }
        if ($lineCount > 2) {
            $pushCandidate(implode('', $cleaned));
        }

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
