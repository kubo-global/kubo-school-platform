<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * tools/kubo/kubo runs on the bash 3.2 that macOS ships. In a UTF-8 locale that
 * bash reads a byte of a character such as ● as part of a variable name, so
 * "$g●" asks for an unknown variable and `set -u` stops the script. A variable
 * right before such a character needs braces: "${g}●".
 */
class KuboCliScriptTest extends TestCase
{
    #[Test]
    public function no_variable_runs_into_a_non_ascii_character(): void
    {
        $lines = file(__DIR__.'/../../tools/kubo/kubo');
        $bad = [];
        foreach ($lines as $i => $line) {
            if (preg_match('/\$[A-Za-z_][A-Za-z0-9_]*[^\x00-\x7F]/', $line)) {
                $bad[] = ($i + 1).': '.trim($line);
            }
        }

        $this->assertSame([], $bad, 'Brace these variables, as ${g}●:');
    }
}
