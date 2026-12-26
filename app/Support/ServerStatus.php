<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * What the person who looks after the server asks first, for the school to read
 * out over the phone when there is no way in from outside. No people, passwords
 * or addresses in it. Every line survives its own failure: this page is opened
 * when something is already wrong.
 */
class ServerStatus
{
    /** An update and a night's backup still fit; below this someone has to look. */
    public const LOW_DISK_BYTES = 2 * 1024 ** 3;

    /** @return list<array{label: string, value: string, wrong: bool}> */
    public static function lines(): array
    {
        $free = self::freeBytes();

        return array_values(array_filter([
            // Not on the public demo, where anyone can sign in.
            config('app.demo') ? null : self::line('Server', Server::name()),
            self::line('KUBO version', self::version()),
            self::line('Date and time', now()->format('j F Y, H:i').' ('.config('app.timezone').')'),
            self::line('On since', self::onSince()),
            self::line('Free space', $free === null ? 'unknown' : self::gigabytes($free).' GB'.(self::diskLow() ? ', almost full' : ''), self::diskLow()),
            self::kolibri(),
        ]));
    }

    public static function diskLow(): bool
    {
        $free = self::freeBytes();

        return $free !== null && $free < self::LOW_DISK_BYTES;
    }

    private static ?int $fakeFree = null;

    /** For tests: as if this many bytes are free; null to stop. */
    public static function fakeFreeBytes(?int $bytes): void
    {
        self::$fakeFree = $bytes;
    }

    private static function freeBytes(): ?int
    {
        $free = self::$fakeFree ?? @disk_free_space(base_path());

        return $free === false ? null : (int) $free;
    }

    private static function gigabytes(int $bytes): string
    {
        return number_format($bytes / 1024 ** 3, 1);
    }

    /** The first letters of the commit and its day, as `kubo status` shows it. */
    private static function version(): string
    {
        try {
            // The web server is another user than the owner of the files, which git refuses otherwise.
            $git = Process::path(base_path())->timeout(3)->run(['git', '-c', 'safe.directory=*', 'log', '-1', '--format=%h %cs']);
            [$commit, $day] = explode(' ', trim($git->output())) + [1 => null];

            return $git->successful() && $day ? $commit.' of '.Carbon::parse($day)->format('j F Y') : 'unknown';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    private static function onSince(): string
    {
        $seconds = (int) @file_get_contents('/proc/uptime');

        return $seconds > 0 ? now()->subSeconds($seconds)->format('j F Y, H:i') : 'unknown';
    }

    private static function kolibri(): array
    {
        $url = rtrim((string) config('kubo-kolibri.kolibri_url'), '/');
        if ($url === '' || ! config('kubo-kolibri.kolibri_password')) {
            return self::line('Kolibri', 'not used here');
        }
        try {
            $answer = Http::connectTimeout(2)->timeout(4)->get($url.'/api/public/info/');
            if ($answer->successful()) {
                return self::line('Kolibri', 'working, version '.($answer->json('kolibri_version') ?: 'unknown'));
            }
        } catch (Throwable) {
            // Said below.
        }

        return self::line('Kolibri', 'does not answer', true);
    }

    /** @return array{label: string, value: string, wrong: bool} */
    private static function line(string $label, string $value, bool $wrong = false): array
    {
        return compact('label', 'value', 'wrong');
    }
}
