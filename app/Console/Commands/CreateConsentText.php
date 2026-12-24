<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\ConsentText;
use App\Support\UdoLanguage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CreateConsentText extends Command
{
    protected $signature = 'udo:consent-text:create
        {version? : Unique consent text version identifier}
        {--purpose= : Short purpose summary}
        {--controller= : Responsible data controller name}
        {--body= : Full approved consent wording}
        {--language= : Language code (en, ta). New versions default to en}
        {--activate : Activate this version and deactivate earlier versions in its language}';

    protected $description = 'Create (and optionally activate) an immutable consent text version';

    public function handle(): int
    {
        $version = $this->argument('version') ?? $this->ask('Version identifier (e.g. v1)');
        $activate = (bool) $this->option('activate');

        $existing = is_string($version) && trim($version) !== ''
            ? ConsentText::where('version', trim($version))->first()
            : null;

        if ($existing !== null) {
            if ($this->option('language') !== null || $this->option('purpose') !== null || $this->option('controller') !== null || $this->option('body') !== null) {
                $this->error('Existing consent text versions are immutable. Create a new version to change wording.');

                return self::FAILURE;
            }

            if (! $activate) {
                $this->error('That consent text version already exists. Pass --activate to activate it.');

                return self::FAILURE;
            }

            DB::transaction(function () use ($existing): void {
                ConsentText::where('active', true)->where('language', $existing->language)
                    ->where('id', '!=', $existing->id)
                    ->update(['active' => false]);

                if (! $existing->active) {
                    $existing->active = true;
                    $existing->save();
                    AuditLog::record(null, $existing, ['active' => false], ['active' => true, 'version' => $existing->version], action: 'consent_text.activated');
                }
            }, 3);

            $this->info("Consent text version {$existing->version} activated.");

            return self::SUCCESS;
        }

        $data = [
            'language' => $this->option('language') ?? 'en',
            'version' => is_string($version) ? trim($version) : '',
            'purpose' => trim((string) ($this->option('purpose') ?? $this->ask('Purpose'))),
            'controller_name' => trim((string) ($this->option('controller') ?? $this->ask('Controller name'))),
            'body' => trim((string) ($this->option('body') ?? $this->ask('Consent wording body'))),
        ];

        $validator = Validator::make($data, [
            'language' => ['required', Rule::in(array_keys(UdoLanguage::SELECTABLE))],
            'version' => ['required', 'string', 'max:64', 'unique:consent_texts,version'],
            'purpose' => ['required', 'string', 'max:500'],
            'controller_name' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $created = DB::transaction(function () use ($validator, $activate): ConsentText {
            if ($activate) {
                ConsentText::where('active', true)->where('language', $validator->validated()['language'])->update(['active' => false]);
            }

            $consentText = ConsentText::create($validator->validated() + ['active' => $activate]);

            AuditLog::record(
                actor: null,
                record: $consentText,
                before: null,
                after: [
                    'version' => $consentText->version,
                    'controller_name' => $consentText->controller_name,
                    'language' => $consentText->language,
                    'active' => $consentText->active,
                ],
                action: 'consent_text.created',
            );

            return $consentText;
        }, 3);

        $this->info("Consent text version {$created->version} created".($created->active ? ' and activated.' : '.'));

        return self::SUCCESS;
    }
}
