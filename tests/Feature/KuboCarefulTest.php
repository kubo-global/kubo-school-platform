<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A big change wants the school's name, makes a backup first, and says when the
 * school is at work. A stand-in for ssh writes down what each step asks of the
 * server, in order; `script` from util-linux makes the terminal.
 */
class KuboCarefulTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir().'/kubo-careful-'.bin2hex(random_bytes(6));
        mkdir($this->home.'/bin', 0700, true);
        mkdir($this->home.'/.config/kubo', 0700, true);
        file_put_contents($this->home.'/.config/kubo/may', "one all\n");
        file_put_contents($this->home.'/schools', "one kubo@one.example /srv/kubo\n");
        file_put_contents($this->home.'/file.json', '{}');
        file_put_contents($this->home.'/list.csv', "Sam,Example\n");
        file_put_contents($this->home.'/bin/ssh', <<<'SH'
            #!/bin/bash
            case "$*" in *" true") exit 0 ;; *"./deploy.sh"*) echo deploy >>"$HOME/ran"; exit "$(cat "$HOME/deploy-exit" 2>/dev/null || echo 0)" ;; esac
            script="$(cat)"
            did() { echo "$1" >>"$HOME/ran"; }
            case "$script" in
                *IN-USE*) did in-use; cat "$HOME/in-use" 2>/dev/null ;;
                *mysqldump*) did backup; [ ! -f "$HOME/no-backup" ] || exit 1; echo /home/kubo/kubo-backups/kubo-1.sql.gz ;;
                *KUBO_STATUS*) ;;
                *deploy.sh.new*) did new-script ;;
                *'grep -q "^kubo:'*) ;;
                *TARGET*|*UP-TO-DATE*) printf 'now: a\nTARGET abc1234 abc1234full\ndigest: d1\n' ;;
                *'[ "$now" = "$1" ]'*) echo "OK: on abc1234" ;;
                *--apply*) did apply; echo "Applied." ;;
                *'rm -rf "$HOME/$1" && mkdir'*) ;;
                *'php artisan "kubo:$1"'*|*'kubo:import'*|*'kubo:install'*|*'kubo:setting "$1" "$2"'*) printf 'A preview\ndigest: d1\n' ;;
                *'rm -'*) did cleanup ;;
            esac
            SH);
        file_put_contents($this->home.'/bin/scp', "#!/bin/bash\nfor to in \"\$@\"; do :; done\ncase \"\$to\" in */) echo dump >\"\${to}kubo-1.sql.gz\" ;; esac\n");
        chmod($this->home.'/bin/ssh', 0700);
        chmod($this->home.'/bin/scp', 0700);
        exec('script --version 2>/dev/null', $out);
        if (! str_contains(implode('', $out), 'util-linux')) {
            $this->markTestSkipped('needs script from util-linux to make a terminal');
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->home));
    }

    #[Test]
    public function an_update_that_failed_says_whether_the_school_can_work(): void
    {
        foreach (['1' => 'did not go through', '3' => 'is CLOSED', '255' => 'the connection dropped'] as $exit => $says) {
            file_put_contents($this->home.'/deploy-exit', (string) $exit);
            [$code, $out] = $this->kubo("one\n", 'deploy', 'one');
            $this->assertNotSame(0, $code);
            $this->assertStringContainsString($says, $out);
        }
    }

    /** @return array<string, array{list<string>, list<string>}> the command, and what the server is asked after the name is typed */
    public static function big(): array
    {
        return [
            'deploy' => [['deploy', 'one'], ['in-use', 'backup', 'new-script', 'deploy']],
            'structure' => [['structure', 'one', 'file.json'], ['in-use', 'backup', 'apply']],
            'rollover' => [['rollover', 'one', 'file.json'], ['in-use', 'backup', 'apply']],
            'import' => [['import', 'one', 'list.csv', 'Grade 1', 'A'], ['in-use', 'backup', 'apply', 'cleanup']],
            'setup, which has no data yet' => [['setup', 'one', 'file.json'], ['in-use', 'apply']],
        ];
    }

    #[Test]
    #[DataProvider('big')]
    public function a_big_change_wants_the_name_of_the_school_and_backs_up_first(array $command, array $asked): void
    {
        foreach (["y\n", "\n", "two\n"] as $typed) {
            [$code, $out] = $this->kubo($typed, ...$command);
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString('Type one to go ahead', $out);
            $this->assertStringContainsString('Stopped. Nothing was changed.', $out);
            $this->assertSame([], array_intersect(['backup', 'apply', 'deploy'], $this->ran()), "typed {$typed}");
        }

        [$code, $out] = $this->kubo(" One\n", ...$command);
        $this->assertSame(0, $code, $out);
        $this->assertSame($asked, $this->ran());
    }

    #[Test]
    #[DataProvider('big')]
    public function an_agent_with_the_digest_is_backed_up_too(array $command, array $asked): void
    {
        [$code, $out] = $this->kubo(null, ...$command);
        $this->assertSame(3, $code, $out);
        $this->assertSame(1, preg_match('/--apply (\S+)/', $out, $next), $out);

        $this->ran();
        [$code, $out] = $this->kubo(null, ...$command, ...['--apply', $next[1]]);
        $this->assertSame(0, $code, $out);
        $this->assertSame($asked, $this->ran());
    }

    #[Test]
    public function a_failed_backup_changes_nothing_and_takes_the_lists_off_the_server(): void
    {
        touch($this->home.'/no-backup');
        [$code, $out] = $this->kubo("one\n", 'import', 'one', 'list.csv', 'Grade 1', 'A');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('nothing was changed', $out);
        $this->assertSame(['in-use', 'backup', 'cleanup'], $this->ran());
    }

    /** As on a school's server: APP_URL is localhost, which sends you on to a name the server itself cannot look up. */
    #[Test]
    public function the_sign_in_page_is_found_where_the_server_sends_you(): void
    {
        file_put_contents($this->home.'/server.php', <<<'PHP'
            <?php
            if (str_starts_with($_SERVER['HTTP_HOST'], 'localhost')) {
                header('Location: http://school.invalid:'.$_SERVER['SERVER_PORT'].$_SERVER['REQUEST_URI'], true, 301);
            } else {
                http_response_code($_SERVER['REQUEST_URI'] === '/login' && ! is_file(__DIR__.'/closed') ? 200 : 503);
            }
            PHP);
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $this->home.'/server.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 100 && ! ($up = @fsockopen('127.0.0.1', $port)); $i++) {
                usleep(50000);
            }
            $this->assertNotFalse($up);
            fclose($up);

            preg_match("/^ANSWERS_SCRIPT='.*?^'$/ms", file_get_contents(__DIR__.'/../../tools/kubo/kubo'), $script);
            file_put_contents($this->home.'/answers.sh', $script[0]."\ncd \"\$(dirname \"\$0\")\" && printf '%s' \"\$ANSWERS_SCRIPT\" | bash -s\n");
            foreach (["http://localhost:{$port}", "\"http://school.invalid:{$port}/\""] as $url) {
                file_put_contents($this->home.'/.env', "APP_URL={$url}\n");
                $this->assertSame('The sign-in page opens.', exec('bash '.escapeshellarg($this->home.'/answers.sh')), $url);
            }

            touch($this->home.'/closed');
            $this->assertSame('', exec('bash '.escapeshellarg($this->home.'/answers.sh')), 'a page that says KUBO is closed is not the sign-in page');
        } finally {
            proc_terminate($server, 9);
            proc_close($server);
        }
    }

    #[Test]
    public function it_says_when_the_school_is_at_work(): void
    {
        file_put_contents($this->home.'/in-use', "IN-USE 4 marks\n");
        $line = 'The school is working in KUBO: someone saved marks in the last half hour (4 min ago).';
        $this->assertStringContainsString($line, $this->kubo("\n", 'deploy', 'one')[1]);

        $waits = json_decode($this->kubo(null, 'deploy', 'one', '--json')[1], true);
        $this->assertStringContainsString($line, implode("\n", (array) $waits['preview']), 'an agent passes it on');
        $this->ran();
        $this->assertSame(0, $this->kubo("one\n", 'deploy', 'one')[0], 'it warns and does not block');
    }

    #[Test]
    public function a_small_change_still_asks_for_a_y(): void
    {
        [$code, $out] = $this->kubo("y\n", 'set', 'one', 'term_mark', 'exam');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('[y/N]', $out);
        $this->assertSame(['apply'], $this->ran());
    }

    #[Test]
    public function the_help_and_the_readme_name_every_command_and_the_page_every_change(): void
    {
        [, $help] = $this->kubo(null, 'help');
        $this->assertStringContainsString("asks a person for the\nschool's name", $help);
        $readme = file_get_contents(__DIR__.'/../../tools/kubo/README.md');
        $page = file_get_contents(__DIR__.'/../../docs/working-safely.md');
        $commands = json_decode($this->kubo(null, 'commands', '--json')[1], true)['commands'];
        $this->assertGreaterThan(30, count($commands));

        foreach (array_column($commands, 'name') as $name) {
            if ($name === 'version') {
                continue;
            }
            $name = str_replace(' ', ' (?:<school> )?', $name);   // support <school> done
            $this->assertMatchesRegularExpression('/^\s*kubo '.$name.'\b/m', $help, "{$name} is not in kubo help");
            $this->assertMatchesRegularExpression('/kubo '.$name.'\b/', $readme, "{$name} is not in the README");
        }
        foreach (array_keys(self::big()) as $big) {
            $this->assertMatchesRegularExpression('/^\| \*\*A (big change|new school)\*\*.*`'.strtok($big, ' ,').'`/m', $page);
        }
    }

    #[Test]
    #[DataProvider('big')]
    public function a_new_computer_may_look_at_a_big_change_and_not_make_it(array $command, array $asked): void
    {
        foreach (['', "one small\n"] as $may) {
            file_put_contents($this->home.'/.config/kubo/may', $may);
            foreach ([[], ['--yes'], ['--apply', 'd1']] as $flags) {
                [$code, $out] = $this->kubo($flags ? null : '', ...$command, ...$flags);
                $this->assertSame(1, $code, $out);
                $this->assertStringContainsString($command[0] === 'deploy' ? 'now: a' : 'A preview', $out);
                $this->assertStringContainsString('Nothing was changed.', $out);
                $this->assertStringContainsString('kubo may one all', $out);
                $this->assertSame([], array_intersect(array_diff($asked, ['cleanup']), $this->ran()));
            }
        }
    }

    #[Test]
    public function small_changes_need_small_and_a_shell_needs_all(): void
    {
        unlink($this->home.'/.config/kubo/may');
        foreach ([['set', 'one', 'term_mark', 'exam'], ['open', 'one', 'year.dates', 'not known'], ['confirm', 'one', 'year.dates'], ['ssh', 'one']] as $command) {
            [$code, $out] = $this->kubo('', ...$command);
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString('may only look at one', $out);
        }
        $this->assertSame([], $this->ran());

        $this->assertSame(0, $this->kubo("y\n", 'may', 'one', 'small')[0]);
        $this->assertSame(0, $this->kubo("y\n", 'set', 'one', 'term_mark', 'exam')[0]);
        $this->assertSame(['apply'], $this->ran());
        $this->assertStringContainsString('more than that', $this->kubo('', 'ssh', 'one')[1]);
    }

    #[Test]
    public function only_a_person_allows_more_and_less_is_always_fine(): void
    {
        $file = $this->home.'/.config/kubo/may';
        file_put_contents($file, "two small\n");
        foreach ([['--yes'], ['--json'], []] as $flags) {
            $this->assertSame(4, $this->kubo(null, 'may', 'one', 'all', ...$flags)[0]);
        }
        $this->assertSame(1, $this->kubo("y\n", 'may', 'one', 'all')[0], 'all wants the name');
        $this->assertSame("two small\n", file_get_contents($file));

        $this->assertSame(0, $this->kubo("one\n", 'may', 'one', 'all')[0]);
        $this->assertSame("two small\none all\n", file_get_contents($file));
        $this->assertSame(['may' => [['school' => 'one', 'may' => 'all']]], json_decode($this->kubo(null, 'may', '--json')[1], true));
        $this->assertSame(0, $this->kubo(null, 'may', 'one', 'look')[0]);
        $this->assertSame("two small\none look\n", file_get_contents($file));
        $this->assertSame(2, $this->kubo(null, 'may', 'one', 'everything')[0]);
    }

    /** What the server was asked since the last time. */
    private function ran(): array
    {
        $file = $this->home.'/ran';
        $ran = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
        @unlink($file);

        return $ran;
    }

    /** With something typed, in a terminal; with null, without one. @return array{int, string} */
    private function kubo(?string $typed, string ...$args): array
    {
        $line = implode(' ', array_map('escapeshellarg', [getenv('KUBO_TEST_BASH') ?: 'bash', realpath(__DIR__.'/../../tools/kubo/kubo'), ...$args]));
        $process = proc_open(
            $typed === null ? ['bash', '-c', $line.' </dev/null'.(in_array('--json', $args) ? '' : ' 2>&1')] : ['script', '-qec', $line, '/dev/null'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $this->home,
            ['HOME' => $this->home, 'PATH' => $this->home.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'), 'SHELL' => '/bin/sh',
                'KUBO_SCHOOLS' => $this->home.'/schools', 'KUBO_TRIES' => '1', 'TERM' => 'xterm', 'LANG' => 'C.UTF-8'],
        );
        stream_set_blocking($pipes[1], false);
        $out = '';
        $until = microtime(true) + 10;
        while (($status = proc_get_status($process))['running'] && microtime(true) < $until) {
            $out .= stream_get_contents($pipes[1]);
            if ($typed !== null && preg_match('/(to stop: |\[y\/N\] )$/', $out)) {
                fwrite($pipes[0], $typed);
                $typed = null;
            }
            usleep(5000);
        }
        $out .= stream_get_contents($pipes[1]);
        $this->assertFalse($status['running'], "kubo is still waiting:\n".$out);
        proc_close($process);

        return [$status['exitcode'], $out];
    }
}
