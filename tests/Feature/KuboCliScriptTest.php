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
            'a school' => [['status', 'al'], ['albreda']],
            'a command' => [['stat'], ['status']],
            'a command with a space in the catalog, once' => [['support'], ['support']],
            'every school' => [['deploy', ''], ['theswallow', 'albreda']],
            'after a flag' => [['--json', 'status', 'al'], ['albreda']],
            'after a flag with a value' => [['--year', '2025 - 2026', 'reports', 'albreda', 'c'], ['cards']],
            'a turn' => [['clients', '--turn', 'l'], ['left']],
            'an action for the lab' => [['clients', 'albreda', 'do', 're'], ['restart']],
            'an action for one client' => [['client', 'albreda', '4', 'do', 'id'], ['identify']],
            'a flag' => [['deploy', 'albreda', '--y'], ['--yes', '--year']],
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
        $this->assertSame([$dir.'/teachers.csv'], $this->complete(['teachers', 'albreda', $dir.'/t']));
        $this->assertSame(['remove'], $this->complete(['photo', 'albreda', 'rem']));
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
        file_put_contents($list, "theswallow kubo@one.example /srv/kubo\nalbreda kubo@two.example /srv/kubo\n");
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

    /** @return array{0: int, 1: string, 2: string} the exit code, stdout and stderr */
    private function kubo(string ...$args): array
    {
        $process = proc_open(
            [getenv('KUBO_TEST_BASH') ?: 'bash', __DIR__.'/../../tools/kubo/kubo', ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, ['HOME' => sys_get_temp_dir(), 'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'LANG' => 'C.UTF-8'],
        );
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
