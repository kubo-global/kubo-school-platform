<?php

namespace App\Support;

use App\Models\BackupLog;
use App\Models\School;
use App\Models\SchoolConfig;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The school's backups as the school sees them: the newest copy on its own
 * server and the newest copy away from it, each late after its own number of
 * days, and whom to call when one is. A copy on the server is made every night;
 * one away from the school is what survives the server itself failing.
 */
class BackupStatus
{
    /** kind => [label, late after this many days] */
    public const KINDS = [
        BackupLog::LOCAL => ['On the school\'s server', 2],
        BackupLog::OFFSITE => ['Away from the school', 7],
    ];

    /** Roles that see the status; whoever manages backups sees it too. */
    public const SEEN_BY = ['headmaster', 'admin', 'system_admin'];

    public static function canSee(?User $user): bool
    {
        return $user !== null && ($user->hasAnyRole(self::SEEN_BY) || $user->can('manage backups'));
    }

    /**
     * One row per kind of copy: label, the newest successful backup's time (or
     * null) and whether it is late.
     *
     * @return list<array{copy: string, label: string, last: ?Carbon, late: bool, days: int}>
     */
    public static function copies(): array
    {
        $rows = [];
        foreach (self::KINDS as $copy => [$label, $days]) {
            $last = BackupLog::lastSuccessful($copy)?->created_at;
            $rows[] = [
                'copy' => $copy,
                'label' => $label,
                'last' => $last,
                'late' => $last === null || $last->lt(now()->subDays($days)),
                'days' => $days,
            ];
        }

        return $rows;
    }

    public static function anyLate(): bool
    {
        return collect(self::copies())->contains('late', true);
    }

    /** "last night", "today", "3 days ago", or "never". */
    public static function when(?Carbon $at): string
    {
        if ($at === null) {
            return 'never';
        }
        if ($at->isToday()) {
            return $at->hour < 6 ? 'last night' : 'today';
        }
        if ($at->isYesterday()) {
            return $at->hour >= 18 ? 'last night' : 'yesterday';
        }

        return (int) $at->copy()->startOfDay()->diffInDays(now()->startOfDay()).' days ago';
    }

    /** Where a kind of copy is, inside a sentence. */
    public const WHERE = [
        BackupLog::LOCAL => 'on the school\'s server',
        BackupLog::OFFSITE => 'away from the school',
    ];

    /** One copy in words: what is late, or when it was made. */
    public static function sentence(array $row): string
    {
        $where = self::WHERE[$row['copy']];
        if (! $row['late']) {
            return ucfirst($where).': '.self::when($row['last']);
        }
        if ($row['last'] === null) {
            return 'No backup '.$where.' yet';
        }
        $days = (int) $row['last']->copy()->startOfDay()->diffInDays(now()->startOfDay());

        return 'No backup '.$where.' for '.$days.' days';
    }

    /** The dashboard's line: what is late, or that all is well. */
    public static function summary(): string
    {
        $late = array_values(array_filter(self::copies(), fn ($r) => $r['late']));

        return $late === []
            ? 'Backups up to date'
            : implode('. ', array_map([self::class, 'sentence'], $late));
    }

    /** Each copy and when it was made, for a closer look (the line's tooltip). */
    public static function detail(): string
    {
        return implode(' ', array_map(
            fn ($r) => ucfirst(self::WHERE[$r['copy']]).': '.self::when($r['last']).'.',
            self::copies(),
        ));
    }

    /** Whom the school calls when backups are late, as set on the Backups page. */
    public static function contact(): ?string
    {
        $value = School::first()?->config(SchoolConfig::BACKUP_CONTACT);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
