<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;

class ChangeUserEmailCommand extends Command
{
    protected $signature = 'user:change-email {email : Present email of the login} {new-email : New email of the login}';

    protected $description = 'Change the email of a login. Needed for people in several companies, whose login no administrator may change.';

    public function handle(AuditLogger $auditLogger): int
    {
        $person = User::findByEmail((string) $this->argument('email'));

        if ($person === null) {
            $this->error('No login has this email address.');

            return self::FAILURE;
        }

        $newEmail = User::normalizeEmail((string) $this->argument('new-email'));
        $validator = Validator::make(['new_email' => $newEmail], ['new_email' => ['required', 'email', 'max:150']]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $oldEmail = $person->email;

        try {
            $person->update(['email' => $newEmail]);
        } catch (UniqueConstraintViolationException) {
            $this->error('This email cannot be used.');

            return self::FAILURE;
        }

        $auditLogger->logForPerson('auth.email_changed', $person, ['email' => $newEmail, 'changed_by' => 'server operator'], oldValues: ['email' => $oldEmail]);

        $this->info("The login {$oldEmail} now has the email {$newEmail}. Open invitations to the old address are no longer valid.");

        return self::SUCCESS;
    }
}
