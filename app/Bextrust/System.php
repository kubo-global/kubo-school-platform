<?php

namespace App\Bextrust;

use App\Bextrust\Kinds\ClassImport;
use App\Bextrust\Kinds\ClassList;
use App\Models\OperationReceipt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * KUBO as a system behind a Bextrust gate: the four calls of the Bextrust Action Protocol
 * (bextrust/0) over the kinds below. `php artisan bextrust <call>` is its command line binding.
 */
class System
{
    public const NAME = 'kubo';

    /** The code a preview runs under; its digest is the version every effect names. */
    private const CODE = [
        'app/Operations/ClassImport.php',
        'app/Bextrust/System.php',
        'app/Bextrust/Kinds/Classes.php',
        'app/Bextrust/Kinds/ClassList.php',
        'app/Bextrust/Kinds/ClassImport.php',
    ];

    /** The tables the kinds can change, for the state fingerprint. */
    private const TABLES = ['users', 'profiles', 'enrollments', 'model_has_roles', 'operation_receipts'];

    private array $kinds;

    public function __construct()
    {
        foreach ([new ClassList, new ClassImport] as $k) {
            $this->kinds[$k->describe()['kind']] = $k;
        }
    }

    public static function version(): string
    {
        return 'sha-256:'.hash('sha256', implode("\n", array_map(fn ($f) => hash_file('sha256', base_path($f)), self::CODE)));
    }

    public function describe(): array
    {
        return [
            'protocol' => Protocol::VERSION,
            'system' => self::NAME,
            'version' => self::version(),
            'state' => true,
            'kinds' => array_values(array_map(fn ($k) => $k->describe(), $this->kinds)),
        ];
    }

    /** The effect of a request, at the time preview fixed. */
    public function preview(mixed $request, ?string $at = null): array
    {
        if (! $request instanceof stdClass || ! is_string($request->kind ?? null)) {
            throw new Problem('invalid-input', 'Not a preview request', 'A preview request is a JSON object with "kind" and "input".');
        }

        return $this->effect($request->kind, $request->input ?? new stdClass, $at ?? gmdate('Y-m-d\TH:i:s\Z'))[0];
    }

    /** @return array{0: array, 1: ?callable} the effect with its digest, and what applying it commits */
    private function effect(string $kind, mixed $input, string $at): array
    {
        $k = $this->kinds[$kind] ?? throw new Problem('unknown-kind', 'No such operation', "{$kind} is not an operation of KUBO. describe lists them.");
        $this->check($input, $k->describe()['input']);
        [$parts, $commit] = $k->compute(Protocol::plain($input) ?: []);

        $effect = ['protocol' => Protocol::VERSION, 'system' => self::NAME, 'kind' => $kind, 'input' => $input,
            'version' => self::version(), 'at' => $at] + $parts;
        $effect['digest'] = Protocol::digest($effect);

        return [$effect, $commit];
    }

    public function apply(mixed $request): array
    {
        $effect = $request->effect ?? null;
        $approval = $request->approval ?? null;
        if (! $effect instanceof stdClass || ! is_string($effect->digest ?? null) || ! is_string($effect->kind ?? null) || ! is_string($effect->at ?? null)) {
            throw new Problem('invalid-input', 'Not an apply request', 'An apply request carries "effect", the whole effect preview returned, and "approval".');
        }
        if (! $approval instanceof stdClass || ! is_string($approval->id ?? null) || ! is_string($approval->by ?? null)) {
            throw new Problem('invalid-input', 'No approval', 'An apply carries the approval it carries out: {"id": ..., "by": ...}.');
        }
        if (array_diff(array_keys(get_object_vars($effect)), Protocol::EFFECT_MEMBERS) || ! hash_equals(Protocol::digest($effect), $effect->digest)) {
            throw new Problem('tampered', 'The effect does not match its digest', 'Nothing was written. Preview again and ask again.');
        }

        // One apply at a time, so the same effect cannot be applied twice side by side.
        return Cache::lock('bextrust-apply', 120)->block(60, function () use ($effect, $approval, $request) {
            if ($done = $this->receipt($effect->kind, $effect->digest)) {
                return $this->answer($done) + ['already' => true];
            }

            [$now, $commit] = $this->effect($effect->kind, $effect->input ?? new stdClass, $effect->at);
            if ($now['digest'] !== $effect->digest) {
                throw new Problem('changed', 'KUBO changed since the preview', $this->whatChanged(Protocol::plain($effect), Protocol::plain($now)));
            }

            $receipt = DB::transaction(function () use ($commit, $effect, $approval, $request) {
                $commit && $commit();

                return OperationReceipt::create([
                    'operation' => $effect->kind,
                    'digest' => substr($effect->digest, strlen('sha-256:')),
                    'effect' => Protocol::plain($effect),
                    'actor' => $approval->by,
                    'approval' => $approval->id,
                    'agent' => is_string($request->agent ?? null) ? $request->agent : null,
                ]);
            });

            return $this->answer($receipt);
        });
    }

    public function state(): array
    {
        $parts = array_map(function ($t) {
            $q = DB::table($t);
            $cols = DB::getSchemaBuilder()->getColumnListing($t);

            return $t.':'.$q->count().':'.(in_array('id', $cols) ? DB::table($t)->max('id') : '').':'.(in_array('updated_at', $cols) ? DB::table($t)->max('updated_at') : '');
        }, self::TABLES);

        return ['fingerprint' => 'sha-256:'.hash('sha256', implode("\n", $parts))];
    }

    private function receipt(string $kind, string $digest): ?OperationReceipt
    {
        return OperationReceipt::where('operation', $kind)->where('digest', substr($digest, strlen('sha-256:')))->first();
    }

    private function answer(OperationReceipt $r): array
    {
        return [
            'protocol' => Protocol::VERSION,
            'system' => self::NAME,
            'kind' => $r->operation,
            'effect' => 'sha-256:'.$r->digest,
            'result' => (object) ($r->effect['result'] ?? []),
            'approval' => ['id' => $r->approval, 'by' => $r->actor],
            'at' => $r->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** In words, what differs between the effect approved and the one KUBO would apply now. */
    private function whatChanged(array $then, array $now): string
    {
        if ($then['version'] !== $now['version']) {
            return 'KUBO was updated since the preview, so the rules it ran under changed. Preview again.';
        }
        $class = fn ($e) => collect($e['changes'] ?? [])->firstWhere('what', 'class');
        if (($a = $class($then)) && ($b = $class($now)) && $a['before'] != $b['before']) {
            $n = $b['before']['pupils'];

            return 'The class has '.($n === 1 ? '1 pupil' : "{$n} pupils")." now, not {$a['before']['pupils']}. Preview again.";
        }
        $differ = array_filter(Protocol::EFFECT_MEMBERS, fn ($m) => $m !== 'digest' && ($then[$m] ?? null) != ($now[$m] ?? null));

        return 'What the preview showed no longer holds ('.implode(', ', $differ).' differ). Preview again.';
    }

    /** The JSON Schema the kinds use: an object, required members, string members, no others. */
    private function check(mixed $input, array $schema): void
    {
        if (! $input instanceof stdClass) {
            throw new Problem('invalid-input', 'The input is not an object', 'The input is a JSON object.');
        }
        $have = get_object_vars($input);
        foreach ($schema['required'] ?? [] as $m) {
            if (! array_key_exists($m, $have)) {
                throw new Problem('invalid-input', 'A member is missing', "The input needs \"{$m}\".");
            }
        }
        $props = (array) $schema['properties'];
        foreach ($have as $m => $v) {
            if (! isset($props[$m])) {
                throw new Problem('invalid-input', 'An unknown member', "\"{$m}\" is not part of this operation's input.");
            }
            if (($props[$m]['type'] ?? null) === 'string' && ! is_string($v)) {
                throw new Problem('invalid-input', 'Not text', "\"{$m}\" is text.");
            }
        }
    }
}
