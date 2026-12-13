<?php

namespace App\Console\Commands;

use App\Operations\ClassTeachers;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Class teachers from a list, in two steps:
 *
 *   kubo:teachers list.csv                       preview: per class, new account, existing one, or left as it is
 *   kubo:teachers list.csv --apply --digest=…    make the accounts and the class teachers
 *
 * The list: one line per class, "grade, class, first name, last name".
 */
class ClassTeachersCommand extends Command
{
    protected $signature = 'kubo:teachers
        {file : The list (CSV: grade, class, first name, last name)}
        {--apply : Apply; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out (e.g. a Bextrust ask), kept on the receipt}';

    protected $description = 'Preview and apply class teachers from a list, making teacher accounts where needed.';

    public function handle(): int
    {
        try {
            $csv = @file_get_contents($this->argument('file'));
            if ($csv === false) {
                throw new InvalidArgumentException('Cannot read the list.');
            }

            if (! $this->option('apply')) {
                $e = ClassTeachers::preview($csv);
                foreach ($e['lines'] as $l) {
                    $what = match ($l['action']) {
                        'new' => 'new account, class teacher',
                        'assign' => 'has an account, becomes class teacher',
                        'keep' => 'left as it is, the class already has a class teacher',
                    };
                    $this->line(sprintf('%-12s %-26s %s', $l['class'], "{$l['first']} {$l['last']}", $what));
                }
                foreach ($e['errors'] as $err) {
                    $this->line("  line {$err['line']}: {$err['note']}");
                }
                $this->line("server: {$e['server']}");
                $this->line("digest: {$e['digest']}");

                return $e['errors'] ? self::FAILURE : self::SUCCESS;
            }

            $digest = (string) $this->option('digest');
            if ($digest === '') {
                throw new InvalidArgumentException('--apply needs --digest from the preview.');
            }
            $result = ClassTeachers::apply($csv, $digest, $this->option('by') ?: null, $this->option('approval') ?: null);
            $this->line('Class teachers set. Receipt '.$result['receipt']->id.'.');
            if ($result['new']) {
                $n = count($result['new']);
                $this->line(($n === 1 ? '1 new account' : "{$n} new accounts").', without a PIN yet. Each teacher chooses one at school with the headmaster, under Users, Set up sign-in.');
            }

            return self::SUCCESS;
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
