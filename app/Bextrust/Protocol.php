<?php

namespace App\Bextrust;

use stdClass;

/**
 * The Bextrust Action Protocol (bextrust/0): the digest of an effect and the JSON it travels in.
 *
 * Values here are JSON as json_decode gives it with objects kept (stdClass), so an empty
 * object and an empty list stay apart: the digest of {"result":{}} is not that of {"result":[]}.
 */
class Protocol
{
    public const VERSION = 'bextrust/0';

    /** The members of an effect, digest included; no other member may be sent. */
    public const EFFECT_MEMBERS = ['protocol', 'system', 'kind', 'input', 'version', 'at', 'seed', 'says', 'changes', 'measures', 'result', 'withheld', 'digest'];

    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    /** RFC 8785: members sorted by their UTF-16 code units, no white space, whole numbers only. */
    public static function canonical(mixed $v): string
    {
        if (is_float($v)) {
            throw new Problem('invalid-input', 'A number with a fraction', 'Numbers in an effect are whole numbers: amounts in cents or whole euros.');
        }
        if ($v instanceof stdClass) {
            $v = get_object_vars($v);
            $keys = array_map('strval', array_keys($v));
            usort($keys, fn ($a, $b) => strcmp(mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'), mb_convert_encoding($b, 'UTF-16BE', 'UTF-8')));

            return '{'.implode(',', array_map(fn ($k) => json_encode($k, self::FLAGS).':'.self::canonical($v[$k]), $keys)).'}';
        }
        if (is_array($v)) {
            if (! array_is_list($v)) {
                return self::canonical((object) $v);
            }

            return '['.implode(',', array_map(self::canonical(...), $v)).']';
        }

        return json_encode($v, self::FLAGS);
    }

    /** "sha-256:" and the hex SHA-256 of the canonical effect without its digest. */
    public static function digest(stdClass|array $effect): string
    {
        $effect = (array) $effect;
        unset($effect['digest']);

        return 'sha-256:'.hash('sha256', self::canonical((object) $effect));
    }

    /** JSON with objects kept as objects; numbers with a fraction stay floats, and canonical() refuses them. */
    public static function decode(string $json): mixed
    {
        return json_decode($json, false, 64, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
    }

    public static function encode(mixed $v): string
    {
        return json_encode($v, self::FLAGS);
    }

    /** A JSON value as PHP arrays, for the system's own code. */
    public static function plain(mixed $v): mixed
    {
        return json_decode(json_encode($v, self::FLAGS), true);
    }
}
