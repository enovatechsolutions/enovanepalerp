<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Str;
use SensitiveParameter;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Exception\RuntimeException;

trait AsksForPassword
{
    private const PASSWORD_LENGTH = 8;

    /**
     * Uses the given password, or asks for one without showing it. An empty answer, and a run without
     * interaction, gives a generated password. Null means that the reason is already on the screen.
     *
     * @return array{password: string, is_generated: bool}|null
     */
    private function choosePassword(string $email, #[SensitiveParameter] ?string $given = null): ?array
    {
        $password = $given;

        if ($password === null) {
            try {
                $password = (string) $this->secret(sprintf('Password for %s (at least %d characters, empty to generate one)', $email, self::PASSWORD_LENGTH), false);
                $repeated = $password === '' ? '' : $this->secret('The same password again', false);
            } catch (MissingInputException $exception) {
                throw $exception;
            } catch (RuntimeException) {
                $this->error('This terminal cannot hide a password while you type it. Add --no-interaction to have one generated.');

                return null;
            }

            if ($password !== $repeated) {
                $this->error('The two passwords are different.');

                return null;
            }
        }

        if ($password === '') {
            return ['password' => Str::password(20, symbols: false), 'is_generated' => true];
        }

        if (Str::length($password) < self::PASSWORD_LENGTH) {
            $this->error(sprintf('The password must have at least %d characters.', self::PASSWORD_LENGTH));

            return null;
        }

        return ['password' => $password, 'is_generated' => false];
    }

    /**
     * @param  array{password: string, is_generated: bool}  $choice
     */
    private function showGeneratedPassword(#[SensitiveParameter] array $choice): void
    {
        if ($choice['is_generated']) {
            $this->line("Password: {$choice['password']}");
            $this->warn('Write it down now. It is not shown again.');
        }
    }
}
