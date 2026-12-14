<?php

namespace App\Console\Commands;

use App\Operations\SchoolInstall;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Set up a fresh install from a school file, in two steps:
 *
 *   kubo:install school.json                      preview what would be created, with a digest
 *   kubo:install school.json --apply --digest=…   set it up exactly so, leave a receipt,
 *                                                 print the first account's password once
 *
 * The same InstallerService as the /install wizard; refuses once a school exists.
 */
class SchoolInstallCommand extends Command
{
    protected $signature = 'kubo:install
        {file : The school file (JSON)}
        {--apply : Set the school up; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out (e.g. a Bextrust ask), kept on the receipt}';

    protected $description = 'Set up a fresh install from a school file (preview first, then apply with its digest).';

    public function handle(): int
    {
        try {
            $raw = @file_get_contents($this->argument('file'));
            $spec = $raw === false ? null : json_decode($raw, true);
            if (! is_array($spec)) {
                throw new InvalidArgumentException('Cannot read the school file as JSON.');
            }
            // An image named in the school file is found next to it, unless its path is absolute.
            $dir = dirname((string) realpath($this->argument('file')));
            foreach (['photo', 'logo'] as $key) {
                $path = $spec['school'][$key] ?? null;
                if (is_string($path) && $path !== '' && ! str_starts_with($path, '/')) {
                    $spec['school'][$key] = $dir.'/'.$path;
                }
            }

            if (! $this->option('apply')) {
                $this->preview(SchoolInstall::preview($spec));

                return self::SUCCESS;
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $result = SchoolInstall::apply($spec, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            $admin = $result['receipt']->effect['admin'];

            $this->line("Set up: {$result['receipt']->effect['school']['name']}. Receipt {$result['receipt']->id}.");
            $this->line("Sign in as {$admin['first_name']} {$admin['last_name']} with password: {$result['password']}");
            $this->line('It is shown only now; KUBO asks for a new one at the first sign-in.');

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function preview(array $e): void
    {
        $this->line("School:   {$e['school']['name']} ({$e['school']['country']})");
        $this->line("Year:     {$e['year']['name']}, {$e['year']['start']} to {$e['year']['end']}");
        foreach ($e['terms'] as $t) {
            $this->line("          {$t['name']}: {$t['start']} to {$t['end']}");
        }
        foreach ($e['classes'] as $grade => $sections) {
            $this->line("Classes:  {$grade}: ".implode(', ', $sections));
        }
        $this->line('Subjects: '.implode(', ', $e['subjects']));
        $this->line('Modules:  '.($e['modules'] === null ? 'the defaults' : implode(', ', $e['modules'])));
        foreach ($e['settings'] as $k => $v) {
            $this->line("Setting:  {$k} = {$v}");
        }
        $this->line("Account:  {$e['admin']['first_name']} {$e['admin']['last_name']} (admin; password generated on apply)");
        foreach ($e['images'] ?? [] as $key => $image) {
            $label = str_pad(($key === 'logo' ? 'Crest' : 'Photo').':', 10);
            $this->line("{$label}{$image['file']} ({$image['sha256']})");
        }
        foreach ($e['unknown'] as $key => $note) {
            $this->line("Unknown:  {$key}: {$note}");
        }
        $this->line("server: {$e['server']}");
        $this->line("digest: {$e['digest']}");
    }
}
