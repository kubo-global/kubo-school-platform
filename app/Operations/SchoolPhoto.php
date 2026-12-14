<?php

namespace App\Operations;

/** The school's photo on the login page (`kubo:school-photo`). */
class SchoolPhoto extends SchoolImage
{
    public const OPERATION = 'school.photo';

    public const COLUMN = 'photo_path';

    public const DIRECTORY = 'school-photos';

    public const NOUN = 'photo';

    public const MAX_BYTES = 8 * 1024 * 1024;

    /** Phones on the school wifi load this every morning: no wider than this. */
    public const MAX_WIDTH = 1600;

    protected function scaled(\GdImage $source, array $info, string $dir, string $name): ?string
    {
        // A photo that is small enough goes in as it came.
        if ($info[0] <= self::MAX_WIDTH) {
            return null;
        }
        imagejpeg(imagescale($source, self::MAX_WIDTH), "{$dir}/{$name}.jpg", 80);

        return self::DIRECTORY."/{$name}.jpg";
    }
}
