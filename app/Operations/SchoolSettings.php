<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\SchoolConfig;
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
 * Only keys in the catalog can be set, and only to the values listed there.
 */
class SchoolSettings
{
    public const OPERATION = 'setting.set';

    /**
     * key => [allowed value names => stored value, default name, what it means].
     * Mirrors the Settings page; JSON-valued settings (hours, modules) are not here.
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
    ];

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
        $spec = self::CATALOG[$key] ?? throw new InvalidArgumentException(
            "Unknown setting '{$key}'. Known: ".implode(', ', array_keys(self::CATALOG)).'.'
        );
        if (! array_key_exists($value, $spec['values'])) {
            throw new InvalidArgumentException(
                "'{$value}' is not a value of {$key}. Allowed: ".implode(', ', array_keys($spec['values'])).'.'
            );
        }

        $effect = [
            'operation' => self::OPERATION,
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
    public function apply(string $key, string $value, string $digest, ?string $actor = null): OperationReceipt
    {
        return DB::transaction(function () use ($key, $value, $digest, $actor) {
            $effect = $this->preview($key, $value);
            if (! hash_equals($effect['digest'], $digest)) {
                throw new RuntimeException('The setting is not what the preview showed (digest differs). Preview again.');
            }

            if ($effect['changes']) {
                SchoolConfig::updateOrCreate(
                    ['school_id' => $this->school->id, 'key' => $key],
                    ['value' => self::CATALOG[$key]['values'][$value]],
                );
            }

            return OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect,
                'actor' => $actor,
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
        $name = array_search($stored, $spec['values'], true);

        // A stored value outside the catalog is reported as it is, never hidden.
        return $name === false ? (is_scalar($stored) ? (string) $stored : json_encode($stored)) : $name;
    }

    /** sha256 over the effect's fields in a fixed order. */
    public static function digest(array $effect): string
    {
        $fields = [];
        foreach (['operation', 'school_id', 'key', 'from', 'to'] as $field) {
            $fields[$field] = $effect[$field];
        }

        return hash('sha256', json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
