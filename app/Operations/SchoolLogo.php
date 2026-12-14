<?php

namespace App\Operations;

/**
 * The school's crest: on the login page, the report books and the other
 * printed reports (`kubo:school-logo`).
 */
class SchoolLogo extends SchoolImage
{
    public const OPERATION = 'school.logo';

    public const COLUMN = 'logo_path';

    public const DIRECTORY = 'logos';

    public const NOUN = 'crest';

    public const MAX_BYTES = 2 * 1024 * 1024;

    /** Shown at most a few centimetres wide, on a page or on paper. */
    public const MAX_WIDTH = 600;

    protected function scaled(\GdImage $source, array $info, string $dir, string $name): ?string
    {
        // Always PNG: it keeps a transparent background, and every report
        // renderer reads it (not every one reads WebP).
        imagepalettetotruecolor($source);
        $image = $info[0] > self::MAX_WIDTH ? imagescale($source, self::MAX_WIDTH) : $source;
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagepng($image, "{$dir}/{$name}.png", 6);

        return self::DIRECTORY."/{$name}.png";
    }
}
