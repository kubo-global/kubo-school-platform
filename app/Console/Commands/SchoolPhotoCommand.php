<?php

namespace App\Console\Commands;

use App\Operations\SchoolPhoto;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * The school's photo on the login page, from the machine, in two steps:
 *
 *   kubo:school-photo /path/photo.jpg                      preview: from, to, digest; writes nothing
 *   kubo:school-photo /path/photo.jpg --apply --digest=…   set it, leave a receipt
 *   kubo:school-photo --remove [--apply --digest=…]        take it away
 *
 * --json prints the same as one JSON object, for tools that drive this command.
 */
class SchoolPhotoCommand extends Command
{
    protected $signature = 'kubo:school-photo
        {file? : A JPG, PNG or WebP photo of the school}
        {--remove : Take the photo away}
        {--apply : Apply the change; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out, kept on the receipt}
        {--json : Print JSON}';

    protected $description = 'Preview or set the school photo on the login page (preview first, then apply with its digest).';

    public function handle(): int
    {
        try {
            $file = $this->argument('file');
            if ($file === null && ! $this->option('remove')) {
                $path = \App\Models\School::first()?->photo_path;

                return $this->out(['photo' => $path], 'The school photo is '.($path ?? 'not set').'.');
            }
            if ($file !== null && $this->option('remove')) {
                throw new InvalidArgumentException('Give a file or --remove, not both.');
            }

            $photo = SchoolPhoto::forSchool();
            if (! $this->option('apply')) {
                $effect = $photo->preview($file);

                return $this->out(['preview' => $effect], $effect['changes']
                    ? "The photo would go from ".($effect['from'] ?? 'none')." to {$effect['to']}.\nApply with --apply --digest={$effect['digest']}"
                    : 'There is no photo to remove.');
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $receipt = $photo->apply($file, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);

            return $this->out(['applied' => true, 'receipt' => $receipt->id, 'effect' => $receipt->effect],
                'Applied: the school photo is now '.($receipt->effect['path'] ?? 'not set').". Receipt {$receipt->id}.");
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => 'school-photo', 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1]));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function out(array $data, string $text): int
    {
        if ($this->option('json')) {
            $this->line(json_encode(['command' => 'school-photo', 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES));
        } else {
            $this->line($text);
        }

        return self::SUCCESS;
    }
}
