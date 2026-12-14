<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\School;
use App\Models\User;
use App\Support\Installer\CountryPresets;
use App\Support\Installer\InstallerService;
use App\Support\Server;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Setting up a fresh install from a school file, as a named operation: the
 * same InstallerService the /install wizard commits through, with a preview
 * and a digest first and a receipt after.
 *
 * The school file holds structure only (school, year, classes, subjects,
 * modules, settings, the first account's name), never a password: apply()
 * generates one and returns it once. `school.photo` and `school.logo` may name
 * image files (paths as the caller resolved them); the preview names them by
 * file name and sha256, so the digest covers their bytes, and apply sets them
 * through SchoolPhoto and SchoolLogo, each with its own receipt.
 */
class SchoolInstall
{
    public const OPERATION = 'school.install';

    /** The images a school file may name, and the operation that sets each. */
    private const IMAGES = ['photo' => SchoolPhoto::class, 'logo' => SchoolLogo::class];

    /** Check the school file and describe what would be created. Writes nothing. */
    public static function preview(array $spec): array
    {
        if (InstallerService::isInstalled()) {
            throw new RuntimeException('This install is already set up (a school or an admin account exists).');
        }

        $v = Validator::make($spec, [
            'school.name' => 'required|string|max:255',
            'school.country' => 'required|in:'.implode(',', array_keys(CountryPresets::countries())),
            'school.motto' => 'nullable|string|max:255',
            'school.address' => 'nullable|string|max:255',
            'school.photo' => 'nullable|string',
            'school.logo' => 'nullable|string',
            'year.name' => 'required|string|max:255',
            'year.start' => 'required|date',
            'year.end' => 'required|date|after:year.start',
            'terms' => 'nullable|array',
            'terms.*.name' => 'required|string|max:255',
            'terms.*.start' => 'required|date',
            'terms.*.end' => 'required|date',
            'classes' => 'required|array|min:1',
            'classes.*' => 'integer|min:1|max:26',
            'subjects' => 'nullable|array',
            'subjects.*' => 'string|max:255',
            'modules' => 'nullable|array',
            'modules.*' => 'string|in:'.implode(',', array_keys(config('modules'))),
            'settings' => 'nullable|array',
            'unknown' => 'nullable|array',
            'unknown.*' => 'string|max:255',
            'admin.first_name' => 'required|string|max:255',
            'admin.last_name' => 'required|string|max:255',
        ]);
        if ($v->fails()) {
            throw new InvalidArgumentException(implode(' ', $v->errors()->all()));
        }
        if (isset($spec['admin']['password'])) {
            throw new InvalidArgumentException('Keep passwords out of the school file; one is generated on apply.');
        }

        $preset = CountryPresets::for($spec['school']['country']) ?? [];
        if ($preset) {
            $unknown = array_diff(array_keys($spec['classes']), $preset['grades']);
            if ($unknown) {
                throw new InvalidArgumentException('Not a grade of this country: '.implode(', ', $unknown).'.');
            }
        }
        foreach (array_keys($spec['unknown'] ?? []) as $key) {
            SchoolReadiness::validKey((string) $key);
        }
        foreach ($spec['settings'] ?? [] as $key => $value) {
            SchoolSettings::valueFor((string) $key, (string) $value);
        }

        $classes = [];
        foreach ($spec['classes'] as $grade => $count) {
            $classes[$grade] = $count === 1
                ? [$spec['year']['name']]
                : array_map(fn ($i) => chr(65 + $i), range(0, $count - 1));
        }

        // The school's images: checked now, named by file and bytes in the effect.
        $images = [];
        foreach (self::IMAGES as $key => $operation) {
            if (! empty($spec['school'][$key])) {
                $images[$key] = ['file' => basename($spec['school'][$key]), 'sha256' => $operation::fingerprint($spec['school'][$key])];
            }
        }

        $effect = [
            'operation' => self::OPERATION,
            'server' => Server::name(),
            'school' => array_diff_key($spec['school'], self::IMAGES),
            'year' => $spec['year'],
            'terms' => $spec['terms'] ?? InstallerService::defaultTerms($spec['year']['start'], $spec['year']['end']),
            'classes' => $classes,
            'subjects' => $spec['subjects'] ?? $preset['subjects'] ?? [],
            'modules' => $spec['modules'] ?? null,
            'settings' => $spec['settings'] ?? [],
            'admin' => ['first_name' => $spec['admin']['first_name'], 'last_name' => $spec['admin']['last_name']],
            // What the person filling in the file did not know yet: kubo:readiness
            // keeps listing these until each is confirmed.
            'unknown' => $spec['unknown'] ?? [],
        ];
        // Only when there are any, so a school file without images keeps its digest.
        if ($images) {
            $effect['images'] = $images;
        }
        $effect['digest'] = hash('sha256', json_encode(array_diff_key($effect, ['digest' => 1]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $effect;
    }

    /**
     * Set the school up exactly as previewed. Returns the receipt and the
     * generated password for the first (admin) account, shown once.
     *
     * @return array{receipt: OperationReceipt, password: string}
     */
    public static function apply(array $spec, string $digest, ?string $actor = null, ?string $approval = null): array
    {
        $effect = self::preview($spec);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The school file is not what the preview showed (digest differs). Preview again.');
        }

        $password = Str::password(16, symbols: false);
        InstallerService::complete([
            'school' => $effect['school'],
            'year' => $effect['year'],
            'terms' => $effect['terms'],
            'gradeClasses' => $spec['classes'],
            'subjects' => $effect['subjects'],
            'modules' => $effect['modules'],
            'admin' => $effect['admin'] + ['password' => $password],
        ]);

        // The generated password is seen once, on a terminal: KUBO asks for a
        // new one at the first sign-in.
        User::role('admin')->where('first_name', $effect['admin']['first_name'])->where('last_name', $effect['admin']['last_name'])
            ->update(['must_change_password' => true]);

        $settings = new SchoolSettings(School::firstOrFail());
        foreach ($effect['settings'] as $key => $value) {
            $settings->apply($key, (string) $value, $settings->preview($key, (string) $value)['digest'], $actor, $approval);
        }

        // The digest above covered the images' bytes, so these are the files the preview showed.
        foreach (self::IMAGES as $key => $operation) {
            if (isset($effect['images'][$key])) {
                $image = $operation::forSchool();
                $file = $spec['school'][$key];
                $image->apply($file, $image->preview($file)['digest'], $actor, $approval);
            }
        }

        $receipt = OperationReceipt::create([
            'operation' => self::OPERATION,
            'digest' => $effect['digest'],
            'effect' => $effect,
            'actor' => $actor,
            'approval' => $approval,
        ]);

        return ['receipt' => $receipt, 'password' => $password];
    }
}
