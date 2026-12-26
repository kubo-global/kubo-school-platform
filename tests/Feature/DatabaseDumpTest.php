<?php

namespace Tests\Feature;

use App\Support\DatabaseDump;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Needs no KUBO and no database: only files. */
class DatabaseDumpTest extends TestCase
{
    private const WHOLE = "CREATE TABLE `users` (`id` int);\nINSERT INTO `users` VALUES (1);\n-- Dump completed on 2026-07-17 10:00:00\n";

    public static function files(): array
    {
        $marks = str_repeat("INSERT INTO `assessment_scores` VALUES (1,2,72);\n", 50000);
        $gzipped = gzencode($marks.self::WHOLE);

        return [
            'whole, plain' => [self::WHOLE, true],
            'whole, gzipped and longer than one read' => [$gzipped, true],
            'without the date in the closing line' => ["SELECT 1;\n-- Dump completed\n", true],
            'the dump stopped halfway, gzip closed the file well' => [gzencode($marks), false],
            'the file itself is cut off' => [substr($gzipped, 0, intdiv(strlen($gzipped), 2)), false],
            'a remark that quotes the closing line' => ["INSERT INTO `remarks` VALUES ('-- Dump completed", false],
            'empty' => ['', false],
        ];
    }

    #[Test]
    #[DataProvider('files')]
    public function only_a_dump_that_reached_its_end_is_complete(string $content, bool $complete): void
    {
        $path = tempnam(sys_get_temp_dir(), 'kubo-dump-');
        file_put_contents($path, $content);

        $this->assertSame($complete, DatabaseDump::isComplete($path));

        unlink($path);
    }

    #[Test]
    public function a_file_that_is_not_there_is_not_complete(): void
    {
        $this->assertFalse(DatabaseDump::isComplete('/tmp/definitely-not-here-xyz.sql.gz'));
    }
}
