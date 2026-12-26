<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tools/kubo/install.sh, run as people run it: through a pipe, into bash. Each
 * test has a home folder of its own, and a small git repo there stands in for
 * GitHub. KUBO_TEST_BASH=/path/to/bash runs them on another bash, such as 3.2.
 */
class KuboInstallScriptTest extends TestCase
{
    private const SCRIPT = __DIR__.'/../../tools/kubo/install.sh';

    private const REPO = 'https://github.com/kubo-global/kubo-school-platform.git';

    private const SCHOOL = ['myschool', 'kubo@rpi.example', '/var/www/kubo-app'];

    private const LINE = 'myschool kubo@rpi.example /var/www/kubo-app';

    private string $root;

    private string $home;

    private string $shell = '/bin/bash';

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_executable('/usr/bin/setsid')) {
            $this->markTestSkipped('Needs setsid, to run without a terminal.');
        }
        $this->root = sys_get_temp_dir().'/kubo-install-'.bin2hex(random_bytes(4));
        $this->home = $this->root.'/home';
        mkdir($this->home, 0700, true);
        mkdir($this->root.'/github/tools/kubo', 0700, true);
        mkdir($this->root.'/stub');
        copy(__DIR__.'/../../tools/kubo/kubo', $this->root.'/github/tools/kubo/kubo');
        chmod($this->root.'/github/tools/kubo/kubo', 0755);
        file_put_contents($this->home.'/.gitconfig', "[user]\n\tname = Test\n\temail = test@example.org\n"
            ."[url \"file://{$this->root}/github\"]\n\tinsteadOf = ".self::REPO."\n");
        $this->git('github', 'init', '-q', '-b', 'main');
        $this->release('first');
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            exec('rm -rf '.escapeshellarg($this->root));
        }
        parent::tearDown();
    }

    #[Test]
    public function it_installs_kubo_in_a_new_home(): void
    {
        [$code, $out, $err] = $this->install(...self::SCHOOL);

        $this->assertSame(0, $code, $out.$err);
        $this->assertSame(self::LINE."\n", $this->read('.config/kubo/schools'));
        $this->assertStringContainsString('export PATH="$HOME/.local/bin:$PATH"', $this->read('.bashrc'));
        $this->assertStringContainsString(trim($this->read('.ssh/id_ed25519.pub')), $out);
        $this->assertStringNotContainsString('PRIVATE KEY', $out.$err);
        $this->assertStringContainsString('kubo reports myschool', $out);
        // kubo itself, as a new terminal finds it.
        [$code, $list] = $this->run_(['bash', '-c', '. ~/.bashrc; kubo list']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('kubo@rpi.example', $list);
    }

    #[Test]
    public function a_second_run_changes_nothing(): void
    {
        $this->install(...self::SCHOOL);
        $before = $this->snapshot();

        foreach ([self::SCHOOL, []] as $args) {
            [$code, $out, $err] = $this->install(...$args);
            $this->assertSame(0, $code, $out.$err);
            $this->assertSame($before, $this->snapshot());
        }
    }

    #[Test]
    public function a_second_run_updates_kubo_and_keeps_local_changes(): void
    {
        $this->install(...self::SCHOOL);
        file_put_contents($this->home.'/.local/share/kubo/notes', 'mine');
        $this->release('second');
        $this->install();
        $this->assertSame('second', $this->read('.local/share/kubo/notice'));

        file_put_contents($this->home.'/.local/share/kubo/notice', 'mine');
        $this->release('third');
        [$code, $out] = $this->install();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('has local changes in the way', $out);
        $this->assertSame('mine', $this->read('.local/share/kubo/notice'));
        $this->assertSame('mine', $this->read('.local/share/kubo/notes'));
    }

    #[Test]
    public function a_commit_of_your_own_stays(): void
    {
        $this->install(...self::SCHOOL);
        file_put_contents($this->home.'/.local/share/kubo/notes', 'mine');
        $this->git('home/.local/share/kubo', 'add', '.');
        $this->git('home/.local/share/kubo', 'commit', '-qm', 'mine');
        $this->release('second');

        [$code, $out] = $this->install();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Not updated', $out);
        $this->assertSame('mine', $this->read('.local/share/kubo/notes'));
        $this->assertSame('first', $this->read('.local/share/kubo/notice'));
    }

    #[Test]
    public function a_copy_from_before_a_rewritten_history_moves_over_unless_it_holds_your_work(): void
    {
        $github = ['-c', 'user.name=GitHub', '-c', 'user.email=noreply@github.com', 'commit', '-q', '--amend', '--reset-author'];
        $this->git('github', ...$github, ...['-m', 'by GitHub']);
        $this->install(...self::SCHOOL);
        $this->git('github', 'checkout', '-q', '--orphan', 'new');
        $this->release('second');
        $this->git('github', 'branch', '-qM', 'main');

        file_put_contents($this->home.'/.local/share/kubo/notes', 'mine');
        [$code, $out] = $this->install();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('may hold work of your own', $out);
        $this->assertSame('first', $this->read('.local/share/kubo/notice'));

        unlink($this->home.'/.local/share/kubo/notes');
        [$code, $out] = $this->install();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('now follows the new one', $out);
        $this->assertSame('second', $this->read('.local/share/kubo/notice'));
    }

    #[Test]
    public function an_existing_school_list_only_gains_a_line(): void
    {
        mkdir($this->home.'/.config/kubo', 0700, true);
        // No newline at the end, and a school with the same name but other details.
        $list = "# mine\nother kubo@other.example /srv/kubo https://other.example";
        file_put_contents($this->home.'/.config/kubo/schools', $list);

        $this->install(...self::SCHOOL);
        $this->assertSame($list."\n".self::LINE."\n", $this->read('.config/kubo/schools'));

        [, $out] = $this->install('other', 'kubo@changed.example', '/elsewhere');
        $this->assertStringContainsString('already in', $out);
        $this->assertSame($list."\n".self::LINE."\n", $this->read('.config/kubo/schools'));
    }

    #[Test]
    public function an_existing_key_is_used(): void
    {
        mkdir($this->home.'/.ssh', 0700);
        file_put_contents($this->home.'/.ssh/id_rsa', 'secret');
        file_put_contents($this->home.'/.ssh/id_rsa.pub', "ssh-rsa AAAA me@here\n");

        [$code, $out, $err] = $this->install(...self::SCHOOL);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('ssh-rsa AAAA me@here', $out);
        $this->assertStringNotContainsString('secret', $out.$err);
        $this->assertSame(['id_rsa', 'id_rsa.pub'], array_values(array_diff(scandir($this->home.'/.ssh'), ['.', '..'])));
    }

    #[Test]
    public function without_a_terminal_or_arguments_it_says_what_is_missing(): void
    {
        $before = $this->snapshot();
        [$code, , $err] = $this->install();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('bash -s -- <name> <user@host> <app dir>', $err);
        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function at_a_terminal_it_asks_and_asks_again(): void
    {
        if (! is_executable('/usr/bin/script')) {
            $this->markTestSkipped('Needs script, for a terminal.');
        }
        mkdir($this->home.'/.ssh', 0700);
        file_put_contents($this->home.'/.ssh/id_ed25519.pub', "ssh-ed25519 AAAA me@here\n");
        $pipe = 'cat '.escapeshellarg(self::SCRIPT).' | '.escapeshellarg($this->bash());

        [$code, $out] = $this->run_(['script', '-qec', $pipe, '/dev/null'], "my school\nmyschool\nkubo@rpi.example\n\n");
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('try again', $out);
        $this->assertSame(self::LINE."\n", $this->read('.config/kubo/schools'));
    }

    #[Test]
    public function it_makes_no_key_when_the_answer_is_no(): void
    {
        if (! is_executable('/usr/bin/script')) {
            $this->markTestSkipped('Needs script, for a terminal.');
        }
        $pipe = 'cat '.escapeshellarg(self::SCRIPT).' | '.escapeshellarg($this->bash()).' -s -- '.implode(' ', self::SCHOOL);

        [$code, $out] = $this->run_(['script', '-qec', $pipe, '/dev/null'], "n\n");
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Create a new ssh key? [Y/n]', $out);
        $this->assertStringContainsString('without an ssh key', $out);
        $this->assertDirectoryDoesNotExist($this->home.'/.ssh');
        $this->assertSame(self::LINE."\n", $this->read('.config/kubo/schools'));
    }

    /** @return array<string, array{list<string>}> */
    public static function badSchools(): array
    {
        return [
            'two of three' => [['myschool', 'kubo@rpi.example']],
            'a path as name' => [['../x', 'kubo@rpi.example', '/srv/kubo']],
            'a second line in the name' => [["a\nb", 'kubo@rpi.example', '/srv/kubo']],
            'no user' => [['myschool', 'rpi.example', '/srv/kubo']],
            'an ssh option' => [['myschool', '-oProxyCommand=x@y', '/srv/kubo']],
            'a command in the host' => [['myschool', 'kubo@$(id)', '/srv/kubo']],
            'a relative directory' => [['myschool', 'kubo@rpi.example', 'kubo']],
            'a space in the directory' => [['myschool', 'kubo@rpi.example', '/srv/my kubo']],
        ];
    }

    /** @param list<string> $args */
    #[Test]
    #[DataProvider('badSchools')]
    public function a_school_that_does_not_fit_is_refused_before_anything_changes(array $args): void
    {
        $before = $this->snapshot();
        [$code] = $this->install(...$args);

        $this->assertSame(1, $code);
        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function another_kubo_stays_where_it_is(): void
    {
        mkdir($this->home.'/.local/bin', 0700, true);
        symlink('/somewhere/else/kubo', $this->home.'/.local/bin/kubo');
        $before = $this->snapshot();

        [$code, , $err] = $this->install(...self::SCHOOL);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('another kubo', $err);
        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function on_a_mac_it_uses_the_file_the_shell_reads(): void
    {
        $this->stub('uname', 'echo Darwin');
        file_put_contents($this->home.'/.profile', '# mine');
        $this->install(...self::SCHOOL);
        $this->assertStringContainsString('.local/bin', $this->read('.profile'));
        $this->assertFileDoesNotExist($this->home.'/.bash_profile');

        $this->shell = '/bin/zsh';
        $this->install();
        $this->assertStringContainsString('.local/bin', $this->read('.zshrc'));
    }

    #[Test]
    public function on_another_system_it_stops(): void
    {
        $this->stub('uname', 'echo MINGW64_NT');
        $before = $this->snapshot();
        [$code, , $err] = $this->install(...self::SCHOOL);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('macOS and Linux, not on MINGW64_NT', $err);
        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function a_download_that_was_cut_off_runs_nothing(): void
    {
        $script = file_get_contents(self::SCRIPT);
        $before = $this->snapshot();
        $end = strrpos($script, 'main "$@"');
        $this->assertSame("main \"\$@\"\n", substr($script, $end));

        foreach ([0.3, 0.6, 0.9, 1] as $part) {
            $this->run_([$this->bash(), '-s', '--', ...self::SCHOOL], substr($script, 0, (int) ($end * $part)));
            $this->assertSame($before, $this->snapshot());
        }
    }

    /** @return array{0: int, 1: string, 2: string} the exit code, stdout and stderr */
    private function install(string ...$args): array
    {
        return $this->run_([$this->bash(), '-s', '--', ...$args], file_get_contents(self::SCRIPT));
    }

    /**
     * @param  list<string>  $command
     * @return array{0: int, 1: string, 2: string}
     */
    private function run_(array $command, string $stdin = ''): array
    {
        $process = proc_open(
            ['/usr/bin/setsid', '-w', ...$command],
            [0 => ['pipe', 'r'], 1 => ['file', $this->root.'/out', 'w'], 2 => ['file', $this->root.'/err', 'w']],
            $pipes, $this->home,
            ['HOME' => $this->home, 'SHELL' => $this->shell, 'PATH' => $this->root.'/stub:/usr/bin:/bin', 'GIT_CONFIG_NOSYSTEM' => '1'],
        );
        @fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $code = proc_close($process);

        return [$code, file_get_contents($this->root.'/out'), file_get_contents($this->root.'/err')];
    }

    private function bash(): string
    {
        return getenv('KUBO_TEST_BASH') ?: '/bin/bash';
    }

    private function stub(string $name, string $body): void
    {
        file_put_contents($this->root.'/stub/'.$name, "#!/bin/sh\n$body\n");
        chmod($this->root.'/stub/'.$name, 0755);
    }

    /** A new commit on the stand-in for GitHub. */
    private function release(string $notice): void
    {
        file_put_contents($this->root.'/github/notice', $notice);
        $this->git('github', 'add', '.');
        $this->git('github', 'commit', '-qm', $notice);
    }

    private function git(string $dir, string ...$args): void
    {
        [$code, , $err] = $this->run_(['git', '-C', $this->root.'/'.$dir, ...$args]);
        $this->assertSame(0, $code, $err);
    }

    private function read(string $file): string
    {
        return file_get_contents($this->home.'/'.$file);
    }

    /** @return array<string, string> every file in the home folder with its content, git's own records aside */
    private function snapshot(): array
    {
        $files = [];
        $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->home, \FilesystemIterator::SKIP_DOTS));
        foreach ($all as $file) {
            $path = substr($file->getPathname(), strlen($this->home));
            if (! str_contains($path, '/.git/')) {
                $files[$path] = $file->isLink() ? $file->getLinkTarget() : file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
