<?php

namespace App\Support;

/**
 * Tells a whole database dump from one that was cut short.
 *
 * `mysqldump | gzip` ends with gzip's exit code, so a dump that dies halfway
 * looks like a success and leaves a file of a believable size. mysqldump writes
 * its closing line only when it got to the end, so that line is the proof.
 */
class DatabaseDump
{
    private const CLOSING_LINE = '-- Dump completed';

    /** @param string $path a .sql or .sql.gz file made by mysqldump */
    public static function isComplete(string $path): bool
    {
        // gzopen reads a plain file too, and a cut-short archive up to the cut.
        $dump = is_file($path) ? @gzopen($path, 'rb') : false;
        if (! $dump) {
            return false;
        }

        $end = '';
        while (! gzeof($dump)) {
            $chunk = @gzread($dump, 1 << 20);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $end = substr($end.$chunk, -200);
        }
        gzclose($dump);

        // At the start of the last line, so a mark or a remark that quotes it does not count.
        $lastLine = strrchr("\n".rtrim($end), "\n");

        return str_starts_with(ltrim($lastLine, "\n"), self::CLOSING_LINE);
    }
}
