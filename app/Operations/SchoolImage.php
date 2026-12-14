<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\School;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * One of the school's own images (its photo, its crest): set it from a file,
 * or take it away.
 *
 * Preview first (what changes, and a digest), then apply exactly that preview,
 * which leaves a receipt. The settings page, `kubo:install` and the
 * `kubo:school-photo` / `kubo:school-logo` commands all go through here, so a
 * person and an agent change it the same way.
 */
abstract class SchoolImage
{
    /** The operation name on the receipt. */
    public const OPERATION = '';

    /** The column on schools that holds the path under public/. */
    public const COLUMN = '';

    /** The folder under public/ the files go in. */
    public const DIRECTORY = '';

    /** What a person calls it: "photo", "crest". */
    public const NOUN = '';

    public const TYPES = ['jpg', 'jpeg', 'png', 'webp'];

    public const MAX_BYTES = 8 * 1024 * 1024;

    public const MAX_WIDTH = 1600;

    public function __construct(protected School $school)
    {
    }

    public static function forSchool(): static
    {
        $school = School::first();
        if (! $school) {
            throw new RuntimeException('There is no school yet. Install KUBO first.');
        }

        return new static($school);
    }

    /** The image's address for the browser, or null when there is none on disk. */
    public static function url(?School $school): ?string
    {
        $path = $school?->{static::COLUMN};

        return $path && is_file(public_path($path)) ? asset($path) : null;
    }

    /**
     * What applying would do. $file is a path to an image, or null to take it away.
     *
     * @return array{from: ?string, to: string, changes: bool, digest: string}
     */
    public function preview(?string $file): array
    {
        $from = $this->school->{static::COLUMN};
        $to = $file === null ? 'none' : static::fingerprint($file);

        return [
            'from' => $from,
            'to' => $to,
            'changes' => ! ($file === null && $from === null),
            'digest' => hash('sha256', json_encode([static::OPERATION, $this->school->id, $from, $to])),
        ];
    }

    public function apply(?string $file, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        $effect = $this->preview($file);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The '.static::NOUN.' is not what the preview showed (digest differs). Preview again.');
        }

        $old = $this->school->{static::COLUMN};
        $new = $file === null ? null : $this->store($file);

        return DB::transaction(function () use ($effect, $actor, $approval, $old, $new) {
            $this->school->{static::COLUMN} = $new;
            $this->school->save();

            if ($old && $old !== $new && is_file(public_path($old))) {
                @unlink(public_path($old));
            }

            return OperationReceipt::create([
                'operation' => static::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect + ['path' => $new],
                'actor' => $actor,
                'approval' => $approval,
            ]);
        });
    }

    /** Check the file and return what a preview calls it: sha256 of its bytes. */
    public static function fingerprint(string $file): string
    {
        if (! is_file($file)) {
            throw new InvalidArgumentException("There is no file at {$file}.");
        }
        if (filesize($file) > static::MAX_BYTES) {
            throw new InvalidArgumentException('The '.static::NOUN.' is larger than '.(static::MAX_BYTES / 1024 / 1024).' MB.');
        }
        $info = @getimagesize($file);
        $type = $info ? image_type_to_extension($info[2], false) : null;
        if (! in_array($type, static::TYPES, true)) {
            throw new InvalidArgumentException('Use a JPG, PNG or WebP '.static::NOUN.'.');
        }

        return 'sha256:'.hash_file('sha256', $file);
    }

    /**
     * Write a scaled copy and return its path under public/, or null to store
     * the file as it came. Called only when GD is there.
     */
    abstract protected function scaled(\GdImage $source, array $info, string $dir, string $name): ?string;

    /** Copy the image into its folder under public/, made smaller when the server can. */
    private function store(string $file): string
    {
        $dir = public_path(static::DIRECTORY);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}.");
        }

        $info = getimagesize($file);
        $name = 'school-'.$this->school->id.'-'.substr(hash_file('sha256', $file), 0, 12);

        if (extension_loaded('gd')) {
            $source = match ($info[2]) {
                IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
                IMAGETYPE_PNG => @imagecreatefrompng($file),
                IMAGETYPE_WEBP => @imagecreatefromwebp($file),
                default => false,
            };
            if ($source !== false && ($path = $this->scaled($source, $info, $dir, $name)) !== null) {
                return $path;
            }
        }

        $ext = image_type_to_extension($info[2], false);
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        if (! copy($file, "{$dir}/{$name}.{$ext}")) {
            throw new RuntimeException('Could not store the '.static::NOUN.'.');
        }

        return static::DIRECTORY."/{$name}.{$ext}";
    }
}
