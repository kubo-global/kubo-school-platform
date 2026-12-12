<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\User;
use InvalidArgumentException;

/**
 * A staff member's own PIN, typed by them at school on the screen of whoever
 * manages the accounts. Six digits, not one that is guessed first. Setting it
 * also opens the account (first sign-in, or after a lock). The receipt names
 * the account and who was at the screen; the PIN goes nowhere but its hash.
 */
class StaffPin
{
    public const OPERATION = 'user.pin';

    public const LOCK_AFTER = 10;

    /** Why a PIN is refused, or null when it is fine. */
    public static function problem(string $pin): ?string
    {
        if (! preg_match('/^\d{6}$/', $pin)) {
            return 'A PIN is six digits.';
        }
        $d = array_map('intval', str_split($pin));
        $steps = array_unique(array_map(fn ($i) => $d[$i + 1] - $d[$i], range(0, 4)));
        if (count(array_unique($d)) === 1 || $steps === [1] || $steps === [-1]) {
            return 'That PIN is one of the first anyone would try. Choose another.';
        }

        return null;
    }

    public static function set(User $user, string $pin, ?string $actor = null): OperationReceipt
    {
        if ($user->hasRole('student')) {
            throw new InvalidArgumentException('Pupils sign in from the class list, without a PIN.');
        }
        if ($problem = self::problem($pin)) {
            throw new InvalidArgumentException($problem);
        }

        $user->forceFill([
            'password' => bcrypt($pin),
            'uses_pin' => true,
            'sign_in_pending' => false,
            'must_change_password' => false,
            'failed_logins' => 0,
            'locked_at' => null,
        ])->save();

        $effect = ['operation' => self::OPERATION, 'user_id' => $user->id, 'name' => trim("{$user->first_name} {$user->last_name}")];

        return OperationReceipt::create([
            'operation' => self::OPERATION,
            'digest' => hash('sha256', json_encode($effect, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'effect' => $effect,
            'actor' => $actor,
        ]);
    }

    /** Count a wrong try; lock the account at LOCK_AFTER. */
    public static function wrongTry(User $user): void
    {
        $user->failed_logins = $user->failed_logins + 1;
        if ($user->failed_logins >= self::LOCK_AFTER && ! $user->locked_at) {
            $user->locked_at = now();
        }
        $user->save();
    }
}
