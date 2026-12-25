<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** `kubo reports <school>` with a stand-in for ssh, so no server is asked. */
class KuboReportsTest extends TestCase
{
    private const OVERVIEW = "2026-2027, Term 1:\n"
        ."  Nursery 1 - Class 1   26 pupils  marks kept outside KUBO\n"
        ."  Grade 3 - Class 1     27 pupils  27 pupils without remarks\n"
        ."  Grade 4 - Class 1     23 pupils  ready\n";

    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir().'/kubo-reports-'.bin2hex(random_bytes(6));
        mkdir($this->home.'/bin', 0700, true);
        file_put_contents($this->home.'/schools', "one kubo@one.example /srv/kubo\n");
        // Answers the overview, and is silent for the connection test and the check for the command.
        file_put_contents($this->home.'/bin/ssh', "#!/bin/sh\ncase \"\$(cat)\" in *'artisan kubo:reports'*) cat \"\$HOME/answer\" ;; esac\n");
        chmod($this->home.'/bin/ssh', 0700);
    }

    protected function tearDown(): void
    {
        foreach (['bin/ssh', 'schools', 'answer'] as $file) {
            unlink($this->home.'/'.$file);
        }
        foreach (['/bin', '/.ssh', ''] as $dir) {
            rmdir($this->home.$dir);
        }
    }

    #[Test]
    public function the_overview_ends_with_the_commands_that_make_the_files(): void
    {
        $out = $this->reports(self::OVERVIEW, 'reports', 'one');

        $this->assertStringContainsString(self::OVERVIEW."\nTo make them as PDF files on this computer:\n", $out);
        $this->assertStringContainsString("  kubo reports one overview all\n", $out);
        $this->assertStringContainsString("  kubo reports one cards all\n", $out);
        $this->assertStringContainsString("  kubo reports one cards 'Grade 3 - Class 1'\n", $out, 'the first class that has cards');
        $this->assertStringContainsString("  kubo reports one sheets all\n", $out);
        $this->assertStringContainsString("  kubo reports one books all\n", $out);
    }

    #[Test]
    public function the_commands_keep_the_school_year(): void
    {
        $this->assertStringContainsString("  kubo --year '2025 - 2026' reports one cards all\n",
            $this->reports(self::OVERVIEW, '--year', '2025 - 2026', 'reports', 'one'));
    }

    #[Test]
    public function without_a_class_that_has_cards_there_is_nothing_to_make(): void
    {
        $this->assertStringNotContainsString('To make them', $this->reports("2026-2027, Term 1:\n  No classes in this year.\n", 'reports', 'one'));
        $this->assertStringNotContainsString('To make them', $this->reports("2026-2027, Term 1:\n  Nursery 1 - A         26 pupils  marks kept outside KUBO\n", 'reports', 'one'));
    }

    #[Test]
    public function json_stays_one_answer(): void
    {
        $out = $this->reports('{"classes":[]}', 'reports', 'one', '--json');

        $this->assertSame(['school' => 'one', 'command' => 'reports', 'reports' => ['classes' => []]], json_decode($out, true));
    }

    private function reports(string $answer, string ...$args): string
    {
        file_put_contents($this->home.'/answer', $answer);
        $process = proc_open(
            [getenv('KUBO_TEST_BASH') ?: 'bash', __DIR__.'/../../tools/kubo/kubo', ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, ['HOME' => $this->home, 'PATH' => $this->home.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'), 'KUBO_SCHOOLS' => $this->home.'/schools', 'KUBO_TRIES' => '1'],
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $out.$err);

        return $out;
    }
}
