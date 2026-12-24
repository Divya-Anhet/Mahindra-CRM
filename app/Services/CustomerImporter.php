<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\Customer;
use App\Models\CustomerImport;
use App\Models\CustomerImportRow;
use App\Models\User;
use App\Support\MobileNumber;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reads a customer file into review rows. Customers are written only after an admin saves the review.
 */
class CustomerImporter
{
    public const MAX_ROWS = 20000;

    private const HEADINGS = [
        'name' => ['name', 'customer', 'customer name', 'driver name', 'full name'],
        'mobile' => ['mobile', 'mobile no', 'mobile number', 'phone', 'phone no', 'phone number', 'contact', 'contact no', 'contact number', 'whatsapp', 'whatsapp number'],
        'address' => ['address', 'customer address', 'location'],
        'stand_name' => ['stand', 'stand name', 'auto stand', 'auto stand name'],
        'lat' => ['lat', 'latitude'],
        'lng' => ['lng', 'long', 'lon', 'longitude'],
    ];

    public function read(UploadedFile $file, User $actor): CustomerImport
    {
        $rows = $this->classify($this->parse($file));

        return DB::transaction(function () use ($file, $rows, $actor): CustomerImport {
            $import = CustomerImport::create([
                'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'uploaded_by' => $actor->id,
            ]);
            foreach (array_chunk($rows, 500) as $chunk) {
                CustomerImportRow::insert(array_map(fn (array $row): array => ['customer_import_id' => $import->id, ...$row], $chunk));
            }
            AuditLog::record($actor, $import, null, ['rows' => count($rows)], action: 'customer_import.uploaded');

            return $import;
        }, 3);
    }

    /**
     * @param  array<string, int|string|null>  $standMatches  Unmatched stand name hash => chosen stand
     */
    public function save(CustomerImport $import, array $standMatches, User $actor): CustomerImport
    {
        return DB::transaction(function () use ($import, $standMatches, $actor): CustomerImport {
            $locked = $this->lockForReview($import);
            foreach ($this->unmatchedStands($locked) as $hash => $name) {
                if (! empty($standMatches[$hash])) {
                    $locked->rows()->whereNull('stand_id')->where('stand_name', $name)->update(['stand_id' => (int) $standMatches[$hash]]);
                }
            }

            $summary = ['created' => 0, 'linked' => 0, 'existing' => 0,
                'skipped' => $locked->rows()->whereIn('state', ['duplicate', 'invalid'])->count()];
            $now = now('UTC');
            $locked->rows()->whereIn('state', ['new', 'linked', 'existing'])->chunkById(500, function ($rows) use (&$summary, $now): void {
                // The mobile number may have become a customer since the review started.
                $known = Customer::whereIn('mobile', $rows->pluck('mobile'))->lockForUpdate()->get()->keyBy('mobile');
                $inserts = [];
                foreach ($rows as $row) {
                    $details = $row->only(['address', 'lat', 'lng', 'stand_id']);
                    $customer = $known->get($row->mobile);
                    if ($customer === null) {
                        $inserts[] = [...$details, 'name' => $row->name, 'mobile' => $row->mobile, 'source' => 'import', 'created_at' => $now, 'updated_at' => $now];

                        continue;
                    }
                    // Details already in the CRM are kept. The file only fills gaps.
                    $gaps = array_filter($details, fn ($value, string $field): bool => $value !== null && $customer->{$field} === null, ARRAY_FILTER_USE_BOTH);
                    if ($gaps !== []) {
                        $customer->update($gaps);
                    }
                    $summary[$customer->lead_id === null ? 'existing' : 'linked']++;
                }
                if ($inserts !== []) {
                    $created = Customer::insertOrIgnore($inserts);
                    $summary['created'] += $created;
                    $summary['existing'] += count($inserts) - $created;
                }
            });

            return $this->finish($locked, 'saved', $summary, $actor);
        }, 3);
    }

    public function discard(CustomerImport $import, User $actor): CustomerImport
    {
        return DB::transaction(fn (): CustomerImport => $this->finish($this->lockForReview($import), 'discarded', null, $actor), 3);
    }

    /**
     * @return array<string, string> Hash => stand name as written in the file
     */
    public function unmatchedStands(CustomerImport $import): array
    {
        return $import->rows()->whereNull('stand_id')->whereNotNull('stand_name')
            ->whereIn('state', ['new', 'linked', 'existing'])
            ->distinct()->orderBy('stand_name')->pluck('stand_name')
            ->mapWithKeys(fn (string $name): array => [hash('sha256', $name) => $name])->all();
    }

    private function lockForReview(CustomerImport $import): CustomerImport
    {
        $locked = CustomerImport::lockForUpdate()->findOrFail($import->id);
        abort_if($locked->status !== 'review', 409, 'This file has already been saved or discarded.');

        return $locked;
    }

    private function finish(CustomerImport $import, string $status, ?array $summary, User $actor): CustomerImport
    {
        // The uploaded copy of customer details is not needed after the review.
        $import->rows()->delete();
        $import->update(['status' => $status, 'summary' => $summary, 'finished_at' => now('UTC')]);
        AuditLog::record($actor, $import, ['status' => 'review'], ['status' => $status, 'summary' => $summary], action: 'customer_import.'.$status);

        return $import;
    }

    /**
     * @return array<int, array<string, string|int|null>>
     */
    private function parse(UploadedFile $file): array
    {
        $content = (string) file_get_contents($file->getRealPath());
        $content = preg_replace('/\A\xEF\xBB\xBF/', '', $content) ?? $content;
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn (string $mark): int => substr_count($firstLine, $mark))->first();

        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $content);
        rewind($stream);
        $headings = array_map(fn (?string $heading): string => trim(preg_replace('/[^a-z]+/', ' ', mb_strtolower((string) $heading)) ?? ''),
            fgetcsv($stream, null, $delimiter, '"', '') ?: []);
        $columns = [];
        foreach (self::HEADINGS as $field => $aliases) {
            foreach ($headings as $index => $heading) {
                if (in_array($heading, $aliases, true)) {
                    $columns[$field] = $index;
                    break;
                }
            }
        }
        if (! isset($columns['name'], $columns['mobile'])) {
            fclose($stream);
            throw ValidationException::withMessages(['file' => 'The first row needs a "Name" column and a "Mobile" column.']);
        }

        $rows = [];
        $number = 1;
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $number++;
            if (trim(implode('', array_map('strval', $cells))) === '') {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => 'Split the file. One upload can hold '.number_format(self::MAX_ROWS).' customers.']);
            }
            $row = ['row_number' => $number];
            foreach (array_keys(self::HEADINGS) as $field) {
                $value = isset($columns[$field]) ? trim((string) ($cells[$columns[$field]] ?? '')) : '';
                $row[$field] = $value === '' ? null : $value;
            }
            $rows[] = $row;
        }
        fclose($stream);

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The file has no customer rows.']);
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, string|int|null>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function classify(array $rows): array
    {
        $numbers = array_values(array_unique(array_filter(array_map(fn (array $row): ?string => MobileNumber::normalizeDriver($row['mobile']), $rows))));
        $known = [];
        foreach (array_chunk($numbers, 1000) as $chunk) {
            $known += Customer::whereIn('mobile', $chunk)->get(['mobile', 'lead_id'])->keyBy('mobile')->all();
        }
        // Two stands with the same name cannot be told apart, so those rows go to review.
        $stands = AutoStand::get(['id', 'name'])->groupBy(fn (AutoStand $stand): string => $this->standKey($stand->name))
            ->filter(fn ($matches): bool => $matches->count() === 1)->map(fn ($matches): int => $matches->first()->id);

        $seen = [];

        return array_map(function (array $row) use ($known, $stands, &$seen): array {
            $mobile = MobileNumber::normalizeDriver($row['mobile']);
            $issue = match (true) {
                $row['name'] === null => 'The name is missing.',
                mb_strlen($row['name']) > 150 => 'The name is longer than 150 characters.',
                $row['mobile'] === null => 'The mobile number is missing.',
                $mobile === null && preg_match('/E\+/i', $row['mobile']) === 1 => 'Excel shortened this mobile number. Format the column as text and save again.',
                $mobile === null => 'This is not a valid 10-digit Indian mobile number.',
                default => null,
            };
            $state = 'invalid';
            if ($issue === null) {
                $state = match (true) {
                    isset($seen[$mobile]) => 'duplicate',
                    ! isset($known[$mobile]) => 'new',
                    $known[$mobile]->lead_id !== null => 'linked',
                    default => 'existing',
                };
                if ($state === 'duplicate') {
                    $issue = 'Same mobile number as row '.$seen[$mobile].'.';
                }
                $seen[$mobile] ??= $row['row_number'];
            }

            [$lat, $lng] = [$row['lat'], $row['lng']];
            $hasPoint = is_numeric($lat) && is_numeric($lng) && abs((float) $lat) <= 90 && abs((float) $lng) <= 180;
            if ($issue === null && ! $hasPoint && ($lat !== null || $lng !== null)) {
                $issue = 'The location is not valid and will be left blank.';
            }
            $standName = $row['stand_name'] === null ? null : mb_substr($row['stand_name'], 0, 150);

            return [
                'row_number' => $row['row_number'],
                'name' => $row['name'] === null ? null : mb_substr($row['name'], 0, 150),
                'mobile' => $mobile ?? ($row['mobile'] === null ? null : mb_substr($row['mobile'], 0, 40)),
                'address' => $row['address'] === null ? null : mb_substr($row['address'], 0, 500),
                'lat' => $hasPoint ? (float) $lat : null,
                'lng' => $hasPoint ? (float) $lng : null,
                'stand_name' => $standName,
                'stand_id' => $standName === null ? null : $stands->get($this->standKey($standName)),
                'state' => $state,
                'issue' => $issue,
            ];
        }, $rows);
    }

    private function standKey(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($name)) ?? '');
    }
}
