<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\AsksForPassword;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class ResetUserPasswordCommand extends Command
{
    use AsksForPassword;

    protected $signature = 'user:reset-password {email : Email of the login}';

    protected $description = 'Set a new password for a login and end all its sessions. An empty answer generates a password.';

    public function handle(AuditLogger $auditLogger): int
    {
        $person = User::findByEmail((string) $this->argument('email'));

        if ($person === null) {
            $this->error('No login has this email address.');

            return self::FAILURE;
        }

        $choice = $this->choosePassword($person->email);

        if ($choice === null) {
            return self::FAILURE;
        }

        $passwordHash = Hash::make($choice['password']);

        DB::transaction(function () use ($person, $passwordHash): void {
            $person = $person->lockedCopy();
            $person->update(['password' => $passwordHash]);
            $person->revokeTokens();
        });

        $auditLogger->logForPerson('auth.password_changed', $person, ['email' => $person->email, 'changed_by' => 'server operator']);

        $this->info("The password of {$person->email} was changed and all its sessions have ended.");
        $this->showGeneratedPassword($choice);

        return self::SUCCESS;
    }
}
