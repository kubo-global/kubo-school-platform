<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\User;
use InvalidArgumentException;

/**
 * Reset a staff password to a one-off temporary password. It is returned once,
 * to show to the person resetting it, and never stored in clear or in the
 * receipt; the account must choose its own password at the next sign-in. The
 * reset also lifts a lock from too many wrong tries.
 */
class PasswordReset
{
    public const OPERATION = 'user.password-reset';

    /** No 0/o, 1/l/i: it is read off a screen and typed in by hand. */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public static function temporaryPassword(): string
    {
        $groups = [];
        for ($g = 0; $g < 3; $g++) {
            $part = '';
            for ($i = 0; $i < 4; $i++) {
                $part .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $groups[] = $part;
        }

        return implode('-', $groups);
    }

    /** @return array{password: string, receipt: OperationReceipt} */
    public static function reset(User $user, ?string $actor = null): array
    {
        if ($user->hasRole('student')) {
            throw new InvalidArgumentException('Pupils sign in from the class list, without a password.');
        }

        $password = self::temporaryPassword();
        $user->forceFill([
            'password' => bcrypt($password),
            'must_change_password' => true,
            'failed_logins' => 0,
            'locked_at' => null,
        ])->save();

        $effect = ['operation' => self::OPERATION, 'user_id' => $user->id, 'name' => trim("{$user->first_name} {$user->last_name}")];

        $receipt = OperationReceipt::create([
            'operation' => self::OPERATION,
            'digest' => hash('sha256', json_encode($effect, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'effect' => $effect,
            'actor' => $actor,
        ]);

        return ['password' => $password, 'receipt' => $receipt];
    }
}
