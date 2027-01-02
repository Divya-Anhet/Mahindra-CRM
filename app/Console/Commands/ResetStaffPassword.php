<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Rules\LocalPassword;
use App\Services\StaffAuthentication;
use App\Services\StaffManagement;
use App\Support\MobileNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Question\Question;

class ResetStaffPassword extends Command
{
    protected $signature = 'udo:reset-staff-password {--mobile=}';

    protected $description = 'Reset an existing staff password and revoke active sessions and API tokens';

    public function handle(StaffManagement $staff): int
    {
        if (! StaffAuthentication::passwordsEnabled()) {
            $this->error('Enable password authentication to reset a staff password.');

            return self::FAILURE;
        }

        $rawMobile = $this->option('mobile') ?? $this->ask('Staff mobile number (10-digit Indian or E.164)');
        $mobile = MobileNumber::normalize(is_string($rawMobile) ? $rawMobile : null);
        $user = $mobile !== null ? User::where('mobile', $mobile)->first() : null;

        if ($user === null) {
            $this->error('Staff user not found.');

            return self::FAILURE;
        }

        $prompt = StaffAuthentication::productionPasswordsEnabled()
            ? 'New password (at least 12 characters with uppercase, lowercase, and a number)'
            : 'New password (8 digits or at least 12 characters)';
        $passwordQuestion = new Question($prompt);
        $passwordQuestion->setHidden(true)->setHiddenFallback(false);

        $confirmQuestion = new Question('Confirm new password');
        $confirmQuestion->setHidden(true)->setHiddenFallback(false);

        $data = [
            'password' => $this->output->askQuestion($passwordQuestion),
            'password_confirmation' => $this->output->askQuestion($confirmQuestion),
        ];

        $validator = Validator::make($data, [
            'password' => ['bail', 'required', 'string', 'confirmed', new LocalPassword(forProvisioning: true)],
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $staff->resetPassword($user, $validator->validated()['password']);
        $this->info('Staff password updated and existing sessions revoked.');

        return self::SUCCESS;
    }
}
