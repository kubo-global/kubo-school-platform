<?php

namespace App\Support;

/**
 * The server KUBO runs on, by its hostname (rpi-kubo-riverside, ...).
 *
 * Every preview's digest includes it, so a digest someone approved for one
 * school's server is refused on another's: the schools are separate installs
 * whose own ids all start at 1, so the change alone would give the same digest
 * everywhere.
 */
class Server
{
    private static ?string $fake = null;

    public static function name(): string
    {
        return self::$fake ?? (gethostname() ?: 'unknown');
    }

    /** For tests: act as the server with this name; null to stop. */
    public static function fake(?string $name): void
    {
        self::$fake = $name;
    }
}
