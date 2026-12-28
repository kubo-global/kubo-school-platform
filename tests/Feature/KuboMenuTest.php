<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The menu of a bare `kubo`, in a terminal made by util-linux's `script`, with a
 * stand-in for ssh and scp: no server is asked. The stand-in writes down every
 * artisan command it is given, so a test sees what a choice in the menu runs.
 */
class KuboMenuTest extends TestCase
{
    private const DOWN = 'j';

    private const OVERVIEW = "2026-2027, Term 1:\n"
        ."  Grade 3 - Class 1     27 pupils  27 pupils without remarks\n"
        ."  Grade 4 - Class 1     23 pupils  ready\n"
        ."  Nursery 1 - Class 1   26 pupils  marks kept outside KUBO\n";

    private string $home;

    /** @var resource|null */
    private $process = null;

    private array $pipes = [];

    private string $screen = '';

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir().'/kubo-menu-'.bin2hex(random_bytes(6));
        mkdir($this->home.'/bin', 0700, true);
        mkdir($this->home.'/.config/kubo', 0700, true);
        file_put_contents($this->home.'/.config/kubo/may', "one all\n");
        file_put_contents($this->home.'/schools', "one kubo@one.example /srv/kubo\ntwo kubo@two.example /srv/kubo\n");
        file_put_contents($this->home.'/overview', self::OVERVIEW);
        file_put_contents($this->home.'/bin/ssh', <<<'SH'
            #!/bin/bash
            case "$*" in *" true") exit 0 ;; esac   # the connection test
            # the words after "bash -s --" are the app directory and the arguments
            all="$*"; args="${all#*bash -s -- }"
            script="$(cat)"
            case "$script" in
                *'grep -q "^kubo:'*|"") exit 0 ;;
                *'--out='*) echo "$args" >>"$HOME/ran"; echo "folder: /srv/reports/x"; exit 0 ;;
                *'php artisan kubo:reports'*) cat "$HOME/overview" ;;
                *'php artisan "kubo:$1" ${2:+--year'*) echo "export $args" >>"$HOME/ran"; echo '{"grades": []}' ;;
                *'php artisan kubo:pupil'*) echo "pupil $args" >>"$HOME/ran"; echo "Pupil 7 is in Grade 3 - Class 1." ;;
            esac
            SH);
        file_put_contents($this->home.'/bin/scp', "#!/bin/sh\nexit 0\n");
        chmod($this->home.'/bin/ssh', 0700);
        chmod($this->home.'/bin/scp', 0700);
    }

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
        exec('rm -rf '.escapeshellarg($this->home));
    }

    #[Test]
    public function every_command_is_in_the_menu(): void
    {
        $kubo = file_get_contents(__DIR__.'/../../tools/kubo/kubo');
        $start = strpos($kubo, "\nMENU=(");
        $menu = substr($kubo, $start, strpos($kubo, '# --- import ---') - $start);
        // A list and a help are what the menu itself is; one client is picked in the clients' room.
        // What a computer may do is typed on purpose, not picked in passing.
        $elsewhere = ['list', 'client', 'may', 'completion', 'commands', 'version'];

        preg_match("/^CATALOG='(.*?)'$/ms", $kubo, $catalog);
        $missing = [];
        foreach (explode("\n", $catalog[1]) as $line) {
            $command = explode('|', $line)[0];
            $function = preg_quote(str_replace(' ', '_', in_array($command, ['photo', 'logo']) ? 'image' : $command), '/');
            if (! in_array($command, $elsewhere) && ! preg_match('/cmd_'.$function.'\b|"'.$function.'\||menu_file "\$1" '.$function.'\b/', $menu)) {
                $missing[] = $command;
            }
        }

        $this->assertSame([], $missing, 'Put these commands in the menu, or in $elsewhere with the reason:');
    }

    #[Test]
    public function every_line_of_the_menu_fits_a_window_of_80_columns(): void
    {
        $kubo = file_get_contents(__DIR__.'/../../tools/kubo/kubo');
        $start = strpos($kubo, "\nMENU=(");
        preg_match_all('/"[a-z+-]+\|([^"]+)"/', substr($kubo, $start, strpos($kubo, '# --- import ---') - $start), $labels);

        $this->assertGreaterThan(30, count($labels[1]));
        // a line that wraps would leave the last pick on the screen: 7 columns go to the bullet
        // and 11 more to the name of the group, where a line has one
        $width = fn ($label) => str_contains($label, '|') ? strlen(explode('|', $label)[1]) + 11 : strlen($label);
        $this->assertSame([], array_values(array_filter($labels[1], fn ($label) => $width($label) > 72)));
    }

    #[Test]
    public function the_lines_stand_in_groups_each_named_once(): void
    {
        $this->open();
        $this->answer('Which school?', "\r");
        $this->answer('leave', '');
        preg_match_all('/│  (\w[\w ]*?) +[›○]/u', $this->plain($this->screen), $groups);
        $this->assertSame(['Look', 'Every day', 'Set up', 'Server'], $groups[1]);
    }

    #[Test]
    public function a_newer_kubo_is_named_at_the_update_choice(): void
    {
        @mkdir($this->home.'/.config/kubo', 0700, true);
        file_put_contents($this->home.'/.config/kubo/newest', "99.0.0\n");
        $this->open();
        $this->answer('Which school?', '');
        $this->assertStringContainsString('update kubo on this computer: 99.0.0 is ready', $this->screen);
    }

    #[Test]
    public function reports_shows_the_classes_and_makes_the_files_of_the_one_you_pick(): void
    {
        $this->open();
        $this->answer('Which school?', "\r");
        $this->answer('What for one?', str_repeat(self::DOWN, 4)."\r");
        $this->answer('Which PDF files for one?', '');
        $this->assertStringContainsString('Nursery 1 - Class 1', $this->screen, 'the overview is on the screen');
        $this->assertStringNotContainsString('To make them as PDF files', $this->screen);
        $this->answer('Which PDF files for one?', "\r");
        $this->answer('For which class?', str_repeat(self::DOWN, 2)."\r");
        $this->answer('Which term', "Term 2\r");
        $this->past('Copied to this machine');
        $this->answer('What for one?', "\r");   // "leave" is ready on enter
        $this->closed();

        $this->assertMatchesRegularExpression('/^\/srv\/kubo \S+ Grade\\\\ 4\\\\ -\\\\ Class\\\\ 1 \'\' Term\\\\ 2 /', $this->ran());
    }

    #[Test]
    public function back_and_an_empty_line_run_nothing(): void
    {
        $this->open();
        $this->answer('Which school?', self::DOWN."\r");
        $this->answer('What for two?', str_repeat(self::DOWN, 3)."\r");
        $this->answer('People of two?', "\r");
        $this->answer("The pupil's id", "\r");
        $this->answer('People of two?', "k\r");    // up from the first is the last: back
        $this->answer('What for two?', 'q');
        $this->closed();

        $this->assertSame('', $this->ran());
    }

    #[Test]
    #[TestWith(["\033"], 'esc')]
    #[TestWith(["\033[D"], 'left')]
    #[TestWith(["\033OD"], 'left, in application mode')]
    public function a_key_goes_back_one_step_at_a_time(string $back): void
    {
        $this->open();
        $this->answer('Which school?', self::DOWN."\r");
        $this->answer('back to the schools', '');
        $this->assertMatchesRegularExpression('/What for two\?\s+← back/', $this->plain($this->screen));
        $this->answer('What for two?', str_repeat(self::DOWN, 7)."\r");
        $this->answer('Settings of two?', self::DOWN.self::DOWN."\r");
        $this->answer('The photo of two?', $back);
        $this->answer('Settings of two?', "\r");     // still on the photo
        $this->answer('The photo of two?', $back);
        $this->answer('Settings of two?', $back);
        $this->answer('What for two?', $back);
        $this->answer('Which school?', $back);       // nothing before this one
        $this->answer('Which school?', "\r");        // still on two
        $this->answer('What for two?', 'q');
        $this->closed();

        $this->assertSame('', $this->ran());
    }

    #[Test]
    public function back_from_the_classes_or_a_file_is_back_to_the_list_before_it(): void
    {
        $this->open();
        $this->answer('Which school?', "\r");
        $this->answer('What for one?', str_repeat(self::DOWN, 6)."\r");
        $this->answer('The school one?', "\r");
        $this->answer('The structure of one?', self::DOWN."\r");
        $this->answer('The changed file', "\r");
        $this->answer('The structure of one?', "\033");
        $this->answer('The school one?', "\033");
        $this->answer('What for one?', str_repeat('k', 2)."\r");
        $this->answer('Which PDF files for one?', self::DOWN."\r");
        $this->answer('For which class?', "\033");
        $this->answer('Which PDF files for one?', "\r");     // still on the term cards
        $this->answer('For which class?', "\r");
        $this->answer('Which term', "\r");
        $this->past('Copied to this machine');
        $this->answer('What for one?', 'q');
        $this->closed();

        $this->assertCount(1, array_filter(explode("\n", $this->ran())), 'the files are made once');
    }

    #[Test]
    public function a_pupil_is_shown_and_the_name_typed_is_not_kept(): void
    {
        $this->open();
        $this->answer('Which school?', "\r");
        $this->answer('What for one?', str_repeat(self::DOWN, 3)."\r");
        $this->answer('People of one?', "\r");
        $this->answer("The pupil's id", "Sam Example\r");
        $this->answer('And this pupil?', "k\r");
        $this->answer('People of one?', 'q');
        $after = $this->closed();

        $this->assertStringContainsString('pupil /srv/kubo Sam\ Example', $this->ran());
        $this->assertStringContainsString('Pupil 7 is in Grade 3 - Class 1.', $after);
        $this->assertStringNotContainsString('Sam', $after);
    }

    #[Test]
    public function the_structure_comes_as_a_file_only_you_can_read(): void
    {
        $this->open();
        $this->answer('Which school?', "\r");
        $this->answer('What for one?', str_repeat(self::DOWN, 6)."\r");
        $this->answer('The school one?', "\r");
        $this->answer('The structure of one?', "\r");
        $this->past('Saved: ');
        $this->answer('What for one?', "\r");
        $this->closed();

        $files = glob($this->home.'/kubo-files/one/structure-*');
        $this->assertCount(1, $files);
        $this->assertSame("{\"grades\": []}\n", file_get_contents($files[0]));
        $this->assertSame(0600, fileperms($files[0]) & 0777);
    }

    #[Test]
    public function a_shell_on_a_school_you_may_only_look_at_says_why_not(): void
    {
        $this->open();
        $this->answer('Which school?', self::DOWN."\r");
        preg_match('/^MENU=\((.*?)^\)/ms', file_get_contents(__DIR__.'/../../tools/kubo/kubo'), $menu);
        $this->answer('What for two?', str_repeat(self::DOWN, preg_match_all('/^    "/m', $menu[1]) - 1)."\r");
        $this->past('may only look at two');
        $this->answer('What for two?', "\r");
        $this->assertStringContainsString('kubo may two all', $this->closed());
        $this->assertSame('', $this->ran());
    }

    #[Test]
    public function backups_is_one_line_that_makes_one_or_shows_them(): void
    {
        $this->open();
        $this->answer('Which school?', "\r");
        $this->answer('What for one?', str_repeat(self::DOWN, 9)."\r");
        $this->answer('Backups of one?', '');
        $this->assertMatchesRegularExpression('/make one now.*see the ones on the server/s', $this->plain($this->screen));
        $this->answer('Backups of one?', self::DOWN."\r");
        $this->past('Backups on one');
        $this->answer('What for one?', 'q');
        $this->closed();
    }

    private function open(): void
    {
        exec('script --version 2>/dev/null', $out);
        if (! str_contains(implode('', $out), 'util-linux')) {
            $this->markTestSkipped('needs script from util-linux to make a terminal');
        }
        $command = 'stty rows 28 cols 80; exec '.escapeshellarg(getenv('KUBO_TEST_BASH') ?: 'bash').' '.escapeshellarg(realpath(__DIR__.'/../../tools/kubo/kubo'));
        $this->process = proc_open(['script', '-qec', $command, '/dev/null'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $this->pipes, $this->home, [
            'HOME' => $this->home, 'PATH' => $this->home.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'), 'SHELL' => '/bin/sh',
            'KUBO_SCHOOLS' => $this->home.'/schools', 'KUBO_TRIES' => '1', 'TERM' => 'xterm-256color', 'LANG' => 'C.UTF-8',
        ]);
        stream_set_blocking($this->pipes[1], false);
    }

    /** Waits until the terminal shows this, then types. */
    private function answer(string $shown, string $keys): void
    {
        $until = microtime(true) + 8;
        while (! str_contains($this->screen, $shown)) {
            if (microtime(true) > $until) {
                $this->fail("\"{$shown}\" did not come. The end of the screen:\n".substr($this->plain($this->screen), -1500));
            }
            $this->screen .= stream_get_contents($this->pipes[1]);
            usleep(10000);
        }
        if ($keys === '') {
            return;
        }
        // the menu draws its lines after the title; a key typed meanwhile waits for it
        foreach (str_split($keys) as $key) {
            fwrite($this->pipes[0], $key);
        }
        $this->screen = '';
    }

    /**
     * Waits for a message and forgets the screen up to it. The menu from before drew the
     * same title as the one that comes after, and would get the next key too early.
     */
    private function past(string $message): void
    {
        $this->answer($message, '');
        $this->screen = substr($this->screen, strpos($this->screen, $message) + strlen($message));
    }

    /** Waits until kubo is gone; what it left in the terminal. */
    private function closed(): string
    {
        $until = microtime(true) + 15;
        while (proc_get_status($this->process)['running'] && microtime(true) < $until) {
            $this->screen .= stream_get_contents($this->pipes[1]);
            usleep(10000);
        }
        $this->screen .= stream_get_contents($this->pipes[1]);
        $this->assertFalse(proc_get_status($this->process)['running'], 'kubo is still open');
        $this->process = null;

        return $this->plain(substr($this->screen, (int) strrpos($this->screen, "\033[?1049l")));
    }

    private function plain(string $text): string
    {
        return preg_replace('/\033\[[0-9;?]*[A-Za-z]/', '', $text);
    }

    private function ran(): string
    {
        return is_file($this->home.'/ran') ? file_get_contents($this->home.'/ran') : '';
    }
}
