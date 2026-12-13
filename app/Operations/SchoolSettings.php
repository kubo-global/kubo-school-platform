<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\SchoolConfig;
use App\Support\Server;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Changing a school setting as a named operation: preview, then apply.
 *
 * preview() reports the effect (key, from, to) and a digest of it without
 * writing anything. apply() takes that digest back, recomputes it against the
 * current state and refuses when they differ, so what is applied is exactly
 * what was shown: if the setting changed in between, the caller previews again.
 * Every apply leaves a receipt row.
 *
 * Only keys in the catalog can be set: a choice to one of its listed values,
 * a text to any text up to its length, or to "none" to remove it.
 */
class SchoolSettings
{
    public const OPERATION = 'setting.set';

    /** The value that removes a text setting. */
    public const NONE = 'none';

    /**
     * A choice: key => [allowed value names => stored value, default name, what it means].
     * A text: key => [its longest length, default 'none', what it means].
     * Mirrors the Settings and Backups pages; JSON-valued settings (hours, modules) are not here.
     */
    public const CATALOG = [
        SchoolConfig::REPORT_TYPE => [
            'values' => ['term' => 'term', 'book' => 'book'],
            'default' => 'term',
            'about' => 'term: one page per term; book: the annual report book grid',
        ],
        SchoolConfig::TERM_CARD_LAYOUT => [
            'values' => ['default' => 'default', 'albreda' => 'albreda', 'swallow' => 'swallow'],
            'default' => 'default',
            'about' => 'the printed layout of the one-page term card',
        ],
        SchoolConfig::SCOREBOOK_PERIOD_MODE => [
            'values' => ['months' => 'months', 'tests' => 'tests'],
            'default' => 'months',
            'about' => 'months: one column per month; tests: numbered tests',
        ],
        SchoolConfig::TERM_MARK => [
            'values' => ['weighted' => 'weighted', 'exam' => 'exam'],
            'default' => 'weighted',
            'about' => 'weighted: tests and exam by their weights; exam: the exam alone',
        ],
        SchoolConfig::GATE_EXERCISES_BY_LESSON_PLAN => [
            'values' => ['on' => true, 'off' => false],
            'default' => 'off',
            'about' => 'on: pupils only see exercises for topics covered in a lesson plan',
        ],
        SchoolConfig::BACKUP_CONTACT => [
            'text' => 200,
            'default' => self::NONE,
            'about' => 'who the school calls when a backup is late, name and phone; none removes it',
        ],
    ];

    /** The allowed values, for a list: the choices, or what a text may be. */
    public static function allowed(string $key): string
    {
        $spec = self::CATALOG[$key];

        return isset($spec['text'])
            ? "any text up to {$spec['text']} characters, or ".self::NONE
            : implode(' | ', array_keys($spec['values']));
    }

    /** $value as the setting takes it; throws when $key or $value is not allowed. */
    public static function valueFor(string $key, string $value): string
    {
        $spec = self::CATALOG[$key] ?? throw new InvalidArgumentException(
            "Unknown setting '{$key}'. Known: ".implode(', ', array_keys(self::CATALOG)).'.'
        );
        if (isset($spec['text'])) {
            $value = trim($value);
            if ($value === '' || mb_strlen($value) > $spec['text']) {
                throw new InvalidArgumentException(
                    "{$key} takes a text of 1 to {$spec['text']} characters, or ".self::NONE.' to remove it.'
                );
            }

            return $value;
        }
        if (! array_key_exists($value, $spec['values'])) {
            throw new InvalidArgumentException(
                "'{$value}' is not a value of {$key}. Allowed: ".implode(', ', array_keys($spec['values'])).'.'
            );
        }

        return $value;
    }

    public function __construct(private readonly School $school) {}

    public static function forSchool(): self
    {
        $school = School::first() ?? throw new RuntimeException('No school configured.');

        return new self($school);
    }

    /** Every catalog key with its current value name. */
    public function current(): array
    {
        $out = [];
        foreach (self::CATALOG as $key => $spec) {
            $out[$key] = $this->currentName($key);
        }

        return $out;
    }

    /** The effect of setting $key to $value, with its digest. Writes nothing. */
    public function preview(string $key, string $value): array
    {
        $value = self::valueFor($key, $value);

        $effect = [
            'operation' => self::OPERATION,
            'server' => Server::name(),
            'school_id' => $this->school->id,
            'key' => $key,
            'from' => $this->currentName($key),
            'to' => $value,
        ];
        $effect['changes'] = $effect['from'] !== $effect['to'];
        $effect['digest'] = self::digest($effect);

        return $effect;
    }

    /**
     * Apply a previewed effect. $digest must match the preview computed now;
     * a changed setting or a different request is refused.
     */
    public function apply(string $key, string $value, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        return DB::transaction(function () use ($key, $value, $digest, $actor, $approval) {
            $effect = $this->preview($key, $value);
            if (! hash_equals($effect['digest'], $digest)) {
                throw new RuntimeException('The setting is not what the preview showed (digest differs). Preview again.');
            }

            $spec = self::CATALOG[$key];
            $value = $effect['to'];
            if ($effect['changes'] && isset($spec['text']) && $value === self::NONE) {
                SchoolConfig::where('school_id', $this->school->id)->where('key', $key)->delete();
            } elseif ($effect['changes']) {
                SchoolConfig::updateOrCreate(
                    ['school_id' => $this->school->id, 'key' => $key],
                    ['value' => isset($spec['text']) ? $value : $spec['values'][$value]],
                );
            }

            return OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect,
                'actor' => $actor,
                'approval' => $approval,
            ]);
        });
    }

    private function currentName(string $key): string
    {
        $spec = self::CATALOG[$key];
        $stored = $this->school->config($key);
        if ($stored === null) {
            return $spec['default'];
        }
        if (isset($spec['text'])) {
            return is_scalar($stored) ? (string) $stored : json_encode($stored);
        }
        $name = array_search($stored, $spec['values'], true);

        // A stored value outside the catalog is reported as it is, never hidden.
        return $name === false ? (is_scalar($stored) ? (string) $stored : json_encode($stored)) : $name;
    }

    /** sha256 over the effect's fields in a fixed order. */
    public static function digest(array $effect): string
    {
        $fields = [];
        foreach (['operation', 'server', 'school_id', 'key', 'from', 'to'] as $field) {
            $fields[$field] = $effect[$field];
        }

        return hash('sha256', json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
