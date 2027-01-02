<?php

namespace App\Console\Commands;

use App\Enums\StaffRole;
use App\Models\User;
use App\Rules\LocalPassword;
use App\Services\StaffAuthentication;
use App\Services\StaffManagement;
use App\Support\MobileNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Question\Question;

class BootstrapAdmin extends Command
{
    protected $signature = 'udo:bootstrap-admin {--name=} {--mobile=}';

    protected $description = 'Create the initial UDO administrator';

    public function handle(StaffManagement $staff): int
    {
        if (! StaffAuthentication::passwordsEnabled()) {
            $this->error('Enable password authentication to bootstrap an administrator.');

            return self::FAILURE;
        }

        if (User::where('role', StaffRole::Admin->value)->exists()) {
            $this->error('An administrator already exists.');

            return self::FAILURE;
        }

        $prompt = StaffAuthentication::productionPasswordsEnabled()
            ? 'Password (at least 12 characters with uppercase, lowercase, and a number)'
            : 'Local password (8 digits or at least 12 characters)';
        $question = new Question($prompt);
        $question->setHidden(true)->setHiddenFallback(false);

        $rawMobile = $this->option('mobile') ?? $this->ask('Mobile number (10-digit Indian or E.164)');
        $data = [
            'name' => $this->option('name') ?? $this->ask('Name'),
            'mobile' => MobileNumber::normalize(is_string($rawMobile) ? $rawMobile : null),
            'password' => $this->output->askQuestion($question),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:150'],
            'mobile' => ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D', 'unique:users,mobile'],
            'password' => ['bail', 'required', 'string', new LocalPassword(forProvisioning: true)],
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $staff->save(new User, $validator->validated() + ['role' => StaffRole::Admin->value, 'active' => true], null);
        $this->info(StaffAuthentication::productionPasswordsEnabled() ? 'Administrator created.' : 'Local administrator created.');

        return self::SUCCESS;
    }
}
