<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * `kubo update` moves the clone kubo runs from forward on main, and leaves
 * anything of your own alone. A small git repo stands in for GitHub, and kubo
 * runs through a link, as it is installed. KUBO_TEST_BASH picks another bash.
 */
class KuboUpdateTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/kubo-update-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/github/tools/kubo', 0700, true);
        $this->run_('git', 'init', '-q', '-b', 'main', $this->root.'/github');
        $this->release('1.0.0', github: true);
        $this->run_('git', 'clone', '-q', '--depth', '1', 'file://'.$this->root.'/github', $this->root.'/clone');
        symlink($this->root.'/clone/tools/kubo/kubo', $this->root.'/kubo');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    #[Test]
    public function it_moves_to_the_newest_version_once(): void
    {
        $this->release('1.1.0');
        $this->release('1.2.0');

        $this->assertSame([0, "Updated kubo: 1.0.0 to 1.2.0.\n", ''], $this->kubo('update'));
        $this->assertSame("kubo 1.2.0\n", $this->kubo('version')[1]);
        $this->assertSame([0, "kubo 1.2.0 is up to date.\n", ''], $this->kubo('update'));
    }

    #[Test]
    public function an_agent_gets_one_json_answer(): void
    {
        $this->release('1.1.0');

        [$code, $out] = $this->kubo('update', '--json');
        $this->assertSame(0, $code);
        $this->assertSame(['command' => 'update', 'updated' => true, 'from' => '1.0.0', 'to' => '1.1.0'], json_decode($out, true));
        $this->assertFalse(json_decode($this->kubo('update', '--json')[1], true)['updated']);
    }

    #[Test]
    public function a_change_of_your_own_stays(): void
    {
        file_put_contents($this->root.'/clone/notes', 'mine');
        $this->release('1.1.0');
        $this->assertSame(0, $this->kubo('update')[0]);
        $this->assertSame('mine', file_get_contents($this->root.'/clone/notes'));

        file_put_contents($this->root.'/clone/tools/kubo/kubo', "\n# mine\n", FILE_APPEND);
        $this->release('1.2.0');
        [$code, , $err] = $this->kubo('update');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('changes of your own', $err);
        $this->assertStringEndsWith("# mine\n", file_get_contents($this->root.'/clone/tools/kubo/kubo'));
        $this->assertSame("kubo 1.1.0\n", $this->kubo('version')[1]);
    }

    #[Test]
    public function a_copy_from_before_a_rewritten_history_moves_over(): void
    {
        $this->rewrite('1.1.0');

        [$code, $out, $err] = $this->kubo('update');
        $this->assertSame([0, ''], [$code, $err]);
        $this->assertStringContainsString('now follows the new one', $out);
        $this->assertStringContainsString('Updated kubo: 1.0.0 to 1.1.0.', $out);

        $this->release('1.2.0');
        $this->assertSame([0, "Updated kubo: 1.1.0 to 1.2.0.\n", ''], $this->kubo('update'));
    }

    #[Test]
    #[TestWith(['change'])]
    #[TestWith(['new file'])]
    #[TestWith(['commit'])]
    public function a_rewritten_history_never_takes_work_of_your_own(string $work): void
    {
        $clone = $this->root.'/clone';
        $file = $clone.($work === 'new file' ? '/notes' : '/tools/kubo/kubo');
        file_put_contents($file, "\n# mine\n", FILE_APPEND);
        if ($work === 'commit') {
            $this->run_('git', '-C', $clone, '-c', 'user.name=Me', '-c', 'user.email=me@example.org', 'commit', '-qam', 'mine');
        }
        $this->rewrite('1.1.0');

        [$code, , $err] = $this->kubo('update');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('history on GitHub was rewritten', $err);
        $this->assertStringContainsString('never push from this copy', $err);
        $this->assertStringContainsString('next: git -C ', $err);
        $this->assertStringEndsWith("# mine\n", file_get_contents($file));
        $this->assertSame("kubo 1.0.0\n", $this->kubo('version')[1]);
    }

    #[Test]
    public function another_branch_is_left_alone(): void
    {
        $this->run_('git', '-C', $this->root.'/clone', 'checkout', '-q', '-b', 'mine');
        $this->release('1.1.0');

        [$code, , $err] = $this->kubo('update');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not on the branch main', $err);
        $this->assertSame("kubo 1.0.0\n", $this->kubo('version')[1]);
    }

    #[Test]
    public function without_github_or_a_clone_it_says_so(): void
    {
        rename($this->root.'/github', $this->root.'/gone');
        [$code, , $err] = $this->kubo('update');
        $this->assertSame(4, $code);
        $this->assertStringContainsString('cannot reach GitHub', $err);

        exec('rm -rf '.escapeshellarg($this->root.'/clone/.git'));
        [$code, , $err] = $this->kubo('update');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not in a git clone', $err);
    }

    #[Test]
    public function a_school_is_sent_to_deploy(): void
    {
        $this->release('1.1.0');
        [$code, , $err] = $this->kubo('update', 'riverside');
        $this->assertSame(2, $code);
        $this->assertStringContainsString('next: kubo deploy riverside', $err);
        $this->assertSame("kubo 1.0.0\n", $this->kubo('version')[1]);
    }

    #[Test]
    public function it_says_that_a_newer_version_is_ready_until_you_have_it(): void
    {
        mkdir($this->root.'/.config/kubo', 0700, true);
        file_put_contents($this->root.'/.config/kubo/schools', "one kubo@one.example /srv/kubo\n");
        $this->release('1.10.0');

        // The first command looks, and does not wait for the answer.
        $this->assertSame('', $this->kubo('list')[2]);
        $this->assertSame('1.10.0', $this->newest());

        [$code, $out, $err] = $this->kubo('list');
        $this->assertSame(0, $code);
        $this->assertStringNotContainsString('newer', $out);
        $this->assertSame("\nA newer kubo is ready (1.10.0, you have 1.0.0). To get it: kubo update\n", $err);
        $this->assertSame(2, $this->kubo('nonsense')[0], 'the exit code stays');
        $this->assertSame('', $this->kubo('list', '--json')[2]);
        $this->assertStringNotContainsString('newer', implode('', $this->kubo('completion', 'words', 'st')));

        $this->kubo('update');
        $this->assertSame('', $this->kubo('list')[2]);
    }

    #[Test]
    public function it_looks_once_a_day_and_never_minds_being_offline(): void
    {
        mkdir($this->root.'/.config/kubo', 0700, true);
        file_put_contents($this->root.'/.config/kubo/schools', "one kubo@one.example /srv/kubo\n");
        rename($this->root.'/github', $this->root.'/gone');
        $this->assertSame([0, ''], [$this->kubo('list')[0], $this->kubo('list')[2]]);
        $this->assertFileDoesNotExist($this->root.'/.config/kubo/newest');

        rename($this->root.'/gone', $this->root.'/github');
        $this->kubo('list');
        $this->assertSame('1.0.0', $this->newest());
        $this->release('1.1.0');
        $this->kubo('list');
        usleep(500_000);
        $this->assertSame('1.0.0', $this->newest(), 'it looked today already');

        touch($this->root.'/.config/kubo/newest', time() - 90_000);
        $this->kubo('list');
        $this->assertSame('1.1.0', $this->newest('1.1.0'));
    }

    /** The version kubo found on GitHub: it looks in the background, so this waits for it. */
    private function newest(string $until = ''): string
    {
        for ($i = 0; $i < 100; $i++) {
            $found = trim((string) @file_get_contents($this->root.'/.config/kubo/newest'));
            if ($found !== '' && ($until === '' || $found === $until)) {
                break;
            }
            usleep(50_000);
        }

        return $found;
    }

    /** A new version of kubo on the stand-in for GitHub. */
    private function release(string $version, bool $github = false): void
    {
        $kubo = file_get_contents(__DIR__.'/../../tools/kubo/kubo');
        $file = $this->root.'/github/tools/kubo/kubo';
        file_put_contents($file, preg_replace('/^KUBO_VERSION=.*$/m', 'KUBO_VERSION="'.$version.'"', $kubo));
        chmod($file, 0755);
        $this->run_('git', '-C', $this->root.'/github', 'add', '.');
        $this->run_('git', '-C', $this->root.'/github', '-c', 'user.name='.($github ? 'GitHub' : 'Test'), '-c', 'user.email='.($github ? 'noreply@github.com' : 'test@example.org'), 'commit', '-qm', $version);
    }

    /** The history on the stand-in for GitHub starts anew, with nothing in common with the clone. */
    private function rewrite(string $version): void
    {
        $this->run_('git', '-C', $this->root.'/github', 'checkout', '-q', '--orphan', 'new');
        $this->release($version, github: true);
        $this->run_('git', '-C', $this->root.'/github', 'branch', '-qM', 'main');
    }

    /** @return array{0: int, 1: string, 2: string} the exit code, stdout and stderr */
    private function kubo(string ...$args): array
    {
        return $this->exec_([getenv('KUBO_TEST_BASH') ?: 'bash', $this->root.'/kubo', ...$args]);
    }

    private function run_(string ...$command): void
    {
        [$code, , $err] = $this->exec_($command);
        $this->assertSame(0, $code, $err);
    }

    /**
     * @param  list<string>  $command
     * @return array{0: int, 1: string, 2: string}
     */
    private function exec_(array $command): array
    {
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            // The root stops git from finding a repo above the test's own folder.
            $pipes, null, ['HOME' => $this->root, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CEILING_DIRECTORIES' => $this->root],
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
