<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Operations\SchoolImage;
use App\Support\Server;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * One of the school's images from the machine, in two steps (see SchoolPhotoCommand
 * and SchoolLogoCommand):
 *
 *   <command> /path/image.jpg                      preview: from, to, digest; writes nothing
 *   <command> /path/image.jpg --apply --digest=…   set it, leave a receipt
 *   <command> --remove [--apply --digest=…]        take it away
 *   <command>                                      what is set now
 *
 * --json prints the same as one JSON object, for tools that drive this command.
 * The text preview ends in `digest: …`, the line `kubo` reads.
 */
abstract class SchoolImageCommand extends Command
{
    /** @return class-string<SchoolImage> */
    abstract protected function operation(): string;

    /** The name in --json answers: school-photo, school-logo. */
    abstract protected function key(): string;

    public function handle(): int
    {
        $op = $this->operation();
        $noun = $op::NOUN;

        try {
            $file = $this->argument('file');
            if ($file === null && ! $this->option('remove')) {
                $path = School::first()?->{$op::COLUMN};

                return $this->out([$noun => $path], "The school {$noun} is ".($path ?? 'not set').'.');
            }
            if ($file !== null && $this->option('remove')) {
                throw new InvalidArgumentException('Give a file or --remove, not both.');
            }

            $image = $op::forSchool();
            if (! $this->option('apply')) {
                $effect = $image->preview($file);
                if (! $effect['changes']) {
                    return $this->out(['preview' => $effect], "There is no {$noun} to remove; applying changes nothing.\ndigest: {$effect['digest']}");
                }

                return $this->out(['preview' => $effect],
                    "The {$noun} would go from ".($effect['from'] ?? 'none')." to {$effect['to']}.\nserver: ".Server::name()."\ndigest: {$effect['digest']}");
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $receipt = $image->apply($file, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);

            return $this->out(['applied' => true, 'receipt' => $receipt->id, 'effect' => $receipt->effect],
                "Applied: the school {$noun} is now ".($receipt->effect['path'] ?? 'not set').". Receipt {$receipt->id}.");
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($this->option('json')) {
                $this->line(json_encode(['command' => $this->key(), 'ok' => false, 'error' => $e->getMessage(), 'exit' => 1], JSON_UNESCAPED_SLASHES));
            } else {
                $this->error($e->getMessage());
            }

            return self::FAILURE;
        }
    }

    private function out(array $data, string $text): int
    {
        if ($this->option('json')) {
            $this->line(json_encode(['command' => $this->key(), 'ok' => true] + $data + ['exit' => 0], JSON_UNESCAPED_SLASHES));
        } else {
            $this->line($text);
        }

        return self::SUCCESS;
    }
}
