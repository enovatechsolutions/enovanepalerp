<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CloudPlan;
use Illuminate\Console\Command;

/**
 * The only way to become the operator. Nothing in the app can give this right.
 */
class SetCloudOperatorCommand extends Command
{
    protected $signature = 'cloud:operator
        {email : Email of the login}
        {--remove : Take the right away}';

    protected $description = 'Let a login approve companies and payments on a cloud server, or take that right away.';

    public function handle(AuditLogger $auditLogger, CloudPlan $cloudPlan): int
    {
        $person = User::findByEmail((string) $this->argument('email'));

        if ($person === null) {
            $this->error('No login has this email address.');

            return self::FAILURE;
        }

        $isOperator = ! $this->option('remove');

        if ($person->is_operator !== $isOperator) {
            $person->forceFill(['is_operator' => $isOperator])->save();
            $auditLogger->logForPerson('user.operator_changed', $person, ['is_operator' => $isOperator], oldValues: ['is_operator' => ! $isOperator]);
        }

        if (! $isOperator) {
            $this->info("{$person->email} is no longer an operator.");

            return self::SUCCESS;
        }

        $this->info("{$person->email} is an operator now. The page \"Cloud Operator\" is in the menu after signing in again.");
        $this->line('Nobody else should know the password of this login. "php artisan user:reset-password" sets a new one.');

        if (! $cloudPlan->isOn()) {
            $this->warn('The page opens only while CLOUD_ENABLED=true is in the .env file.');
        }

        return self::SUCCESS;
    }
}
