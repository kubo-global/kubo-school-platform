<?php

namespace Tests\Feature;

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
}
