<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tools/kubo/kubo and its install.sh run on the bash 3.2 that macOS ships. In a UTF-8 locale that
 * bash reads a byte of a character such as ● as part of a variable name, so
 * "$g●" asks for an unknown variable and `set -u` stops the script. A variable
 * right before such a character needs braces: "${g}●".
 */
class KuboCliScriptTest extends TestCase
{
    #[Test]
    public function no_variable_runs_into_a_non_ascii_character(): void
    {
        $bad = [];
        foreach (['kubo', 'install.sh'] as $script) {
            foreach (file(__DIR__.'/../../tools/kubo/'.$script) as $i => $line) {
                if (preg_match('/\$[A-Za-z_][A-Za-z0-9_]*[^\x00-\x7F]/', $line)) {
                    $bad[] = $script.':'.($i + 1).': '.trim($line);
                }
            }
        }

        $this->assertSame([], $bad, 'Brace these variables, as ${g}●:');
    }

    #[Test]
    public function a_line_it_cannot_read_gets_the_commands_and_what_was_wrong(): void
    {
        [$code, $out, $err] = $this->kubo('nonsense', 'zsh');
        $this->assertSame(2, $code);
        $this->assertSame('', $out);
        $this->assertStringContainsString('kubo status <school>', $err);
        $this->assertStringContainsString('kubo commands [--json]', $err);
        $this->assertStringEndsWith("kubo: there is no command 'nonsense'.\n", $err);

        [$code, , $err] = $this->kubo('ping', 'extra');
        $this->assertSame(2, $code);
        $this->assertStringEndsWith("kubo: not a kubo command line: kubo ping extra\n", $err);

        [$code, $out] = $this->kubo('nonsense', '--json');
        $this->assertSame(2, $code);
        $this->assertSame(['error' => "there is no command 'nonsense'.", 'hint' => 'kubo commands --json', 'exit' => 2], json_decode($out, true));
    }

    /** @return array<string, array{list<string>, list<string>}> the words on the line, the last one half typed, and what can come next */
    public static function lines(): array
    {
        return [
            'a school' => [['status', 'ri'], ['riverside']],
            'a command' => [['stat'], ['status']],
            'a command with a space in the catalog, once' => [['support'], ['support']],
            'every school' => [['deploy', ''], ['lakeside', 'riverside']],
            'after a flag' => [['--json', 'status', 'ri'], ['riverside']],
            'after a flag with a value' => [['--year', '2025 - 2026', 'reports', 'riverside', 'c'], ['cards']],
            'a turn' => [['clients', '--turn', 'l'], ['left']],
            'an action for the lab' => [['clients', 'riverside', 'do', 're'], ['restart']],
            'an action for one client' => [['client', 'riverside', '4', 'do', 'id'], ['identify']],
            'a flag' => [['deploy', 'riverside', '--y'], ['--yes', '--year']],
            'no school after list' => [['list', ''], []],
            'an unknown command' => [['nope', ''], []],
            'a pattern is only text' => [['status', '*'], []],
        ];
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('lines')]
    public function bash_completes_a_line(array $words, array $expected): void
    {
        $this->assertSame($expected, $this->complete($words));
    }

    #[Test]
    public function bash_completes_files_where_a_command_takes_one(): void
    {
        $dir = realpath(__DIR__.'/../../tools/kubo/examples');
        $this->assertSame([$dir.'/teachers.csv'], $this->complete(['teachers', 'riverside', $dir.'/t']));
        $this->assertSame(['remove'], $this->complete(['photo', 'riverside', 'rem']));
    }

    /**
     * What bash would offer: the script of `kubo completion bash`, with the line as bash hands it over.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private function complete(array $words): array
    {
        $kubo = realpath(__DIR__.'/../../tools/kubo/kubo');
        $list = tempnam(sys_get_temp_dir(), 'kubo');
        file_put_contents($list, "lakeside kubo@one.example /srv/kubo\nriverside kubo@two.example /srv/kubo\n");
        $script = 'k="$1"; kubo() { "$BASH" "$k" "$@"; }; shift; eval "$(kubo completion bash)" || exit 1; '
            .'COMP_WORDS=(kubo "$@"); COMP_CWORD=$#; _kubo; for w in ${COMPREPLY[@]+"${COMPREPLY[@]}"}; do echo "$w"; done';
        $process = proc_open(
            [getenv('KUBO_TEST_BASH') ?: 'bash', '-c', $script, 'bash', $kubo, ...$words],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, ['HOME' => sys_get_temp_dir(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'KUBO_SCHOOLS' => $list],
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $err);
        unlink($list);

        return $out === '' ? [] : explode("\n", rtrim($out));
    }

    /** @return array<string, array{string, list<string>}> a school list, and what kubo says about it */
    public static function lists(): array
    {
        $one = "one kubo@one.example /srv/kubo https://one.example\n";

        return [
            'a good list' => ["# schools\n\n".$one."two kubo@two.example /srv/kubo # no web address\n", []],
            'an empty list' => ['', []],
            'a school twice' => [$one."\n".$one, ['line 3: one is already on line 1, and that is the one used. Remove one of the two.']],
            'a line that misses something' => [$one."two kubo@two.example\n", ['line 2: needs a name, user@host and an app directory. This line is not used.']],
            'the same server for two schools' => [$one."two kubo@one.example /srv/kubo\n", ['line 2: two has the same server and app directory as one.']],
            'two apps on one server' => [$one."two kubo@one.example /srv/demo\n", []],
            'no user' => ["one one.example /srv/kubo\n", ['line 1: the server of one must look like user@host, not one.example.']],
            'no full path' => ["one kubo@one.example srv/kubo\n", ['line 1: the app directory of one must be a full path, such as /var/www/kubo-app, not srv/kubo.']],
            'no web address' => ["one kubo@one.example /srv/kubo one.example\n", ['line 1: the web address of one must start with https://, not one.example.']],
            'two lines stuck together' => [rtrim($one).' '.$one, ['line 1: has more than a name, user@host, app directory and web address. Are two lines stuck together?']],
        ];
    }

    /** @param  list<string>  $problems */
    #[Test]
    #[DataProvider('lists')]
    public function it_warns_about_a_school_list_that_cannot_be_right(string $list, array $problems): void
    {
        $file = $this->listFile($list);

        [$code, , $err] = $this->kubo('list');
        $this->assertSame(0, $code);
        $this->assertSame(array_map(fn ($problem) => "kubo: $file, $problem", $problems), $err === '' ? [] : explode("\n", rtrim($err)));

        [$code, $out] = $this->kubo('list', '--json');
        $this->assertSame(0, $code);
        $this->assertSame($problems, json_decode($out, true, flags: JSON_THROW_ON_ERROR)['problems']);
        $this->assertSame($list, file_get_contents($file), 'the list itself is never changed');
    }

    #[Test]
    public function a_school_that_is_listed_twice_counts_once_by_its_first_line(): void
    {
        $this->listFile("one kubo@first.example /srv/kubo\ntwo kubo@two.example /srv/kubo\none kubo@second.example /srv/kubo\n");

        [, $out] = $this->kubo('list', '--json');
        $this->assertSame(['kubo@first.example', 'kubo@two.example'], array_column(json_decode($out, true)['schools'], 'target'));
    }

    #[Test]
    public function commands_that_do_not_read_the_list_do_not_warn(): void
    {
        $this->listFile("one\n");

        foreach (['version', 'help', 'commands'] as $command) {
            [$code, , $err] = $this->kubo($command);
            $this->assertSame([0, ''], [$code, $err], $command);
        }
        [, $out, $err] = $this->kubo('completion', 'words', '--', 'status', '');
        $this->assertSame(['', ''], [$out, $err]);
    }

    private ?string $list = null;

    private function listFile(string $list): string
    {
        $this->list = tempnam(sys_get_temp_dir(), 'kubo');
        file_put_contents($this->list, $list);

        return $this->list;
    }

    protected function tearDown(): void
    {
        if ($this->list !== null) {
            unlink($this->list);
        }
        parent::tearDown();
    }

    /** @return array{0: int, 1: string, 2: string} the exit code, stdout and stderr */
    private function kubo(string ...$args): array
    {
        $process = proc_open(
            [getenv('KUBO_TEST_BASH') ?: 'bash', __DIR__.'/../../tools/kubo/kubo', ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, ['HOME' => sys_get_temp_dir(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'LANG' => 'C.UTF-8'] + ($this->list === null ? [] : ['KUBO_SCHOOLS' => $this->list]),
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
