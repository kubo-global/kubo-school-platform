<?php

namespace App\Operations;

use App\Models\OperationReceipt;
use App\Models\School;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The school's photo on the login page: set it from a file, or take it away.
 *
 * Preview first (what changes, and a digest), then apply exactly that preview,
 * which leaves a receipt. The settings page and `kubo:school-photo` both go
 * through here, so a person and an agent change it the same way.
 */
class SchoolPhoto
{
    public const OPERATION = 'school.photo';

    public const DIRECTORY = 'school-photos';

    public const TYPES = ['jpg', 'jpeg', 'png', 'webp'];

    public const MAX_BYTES = 8 * 1024 * 1024;

    /** Phones on the school wifi load this every morning: no wider than this. */
    public const MAX_WIDTH = 1600;

    public function __construct(private School $school)
    {
    }

    public static function forSchool(): self
    {
        $school = School::first();
        if (! $school) {
            throw new RuntimeException('There is no school yet. Install KUBO first.');
        }

        return new self($school);
    }

    /** The photo's address for the browser, or null when there is none on disk. */
    public static function url(?School $school): ?string
    {
        $path = $school?->photo_path;

        return $path && is_file(public_path($path)) ? asset($path) : null;
    }

    /**
     * What applying would do. $file is a path to an image, or null to remove the photo.
     *
     * @return array{from: ?string, to: string, changes: bool, digest: string}
     */
    public function preview(?string $file): array
    {
        $from = $this->school->photo_path;

        if ($file === null) {
            $to = 'none';
        } else {
            $this->check($file);
            $to = 'sha256:'.hash_file('sha256', $file);
        }

        $changes = ! ($file === null && $from === null);

        return [
            'from' => $from,
            'to' => $to,
            'changes' => $changes,
            'digest' => hash('sha256', json_encode([self::OPERATION, $this->school->id, $from, $to])),
        ];
    }

    public function apply(?string $file, string $digest, ?string $actor = null, ?string $approval = null): OperationReceipt
    {
        $effect = $this->preview($file);
        if (! hash_equals($effect['digest'], $digest)) {
            throw new RuntimeException('The photo is not what the preview showed (digest differs). Preview again.');
        }

        $old = $this->school->photo_path;
        $new = $file === null ? null : $this->store($file);

        return DB::transaction(function () use ($effect, $actor, $approval, $old, $new) {
            $this->school->photo_path = $new;
            $this->school->save();

            if ($old && $old !== $new && is_file(public_path($old))) {
                @unlink(public_path($old));
            }

            return OperationReceipt::create([
                'operation' => self::OPERATION,
                'digest' => $effect['digest'],
                'effect' => $effect + ['path' => $new],
                'actor' => $actor,
                'approval' => $approval,
            ]);
        });
    }

    private function check(string $file): void
    {
        if (! is_file($file)) {
            throw new InvalidArgumentException("There is no file at {$file}.");
        }
        if (filesize($file) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The photo is larger than 8 MB.');
        }
        $info = @getimagesize($file);
        $type = $info ? image_type_to_extension($info[2], false) : null;
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Use a JPG, PNG or WebP photo.');
        }
    }

    /** Copy the photo into public/school-photos, made smaller when the server can. */
    private function store(string $file): string
    {
        $dir = public_path(self::DIRECTORY);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}.");
        }

        $info = getimagesize($file);
        $name = 'school-'.$this->school->id.'-'.substr(hash_file('sha256', $file), 0, 12);

        // Without GD the photo goes in as it came; with GD it is cut down to a size
        // a phone on the school wifi loads quickly.
        if (extension_loaded('gd') && $info[0] > self::MAX_WIDTH) {
            $source = match ($info[2]) {
                IMAGETYPE_JPEG => imagecreatefromjpeg($file),
                IMAGETYPE_PNG => imagecreatefrompng($file),
                IMAGETYPE_WEBP => imagecreatefromwebp($file),
                default => false,
            };
            if ($source !== false) {
                $scaled = imagescale($source, self::MAX_WIDTH);
                imagejpeg($scaled, "{$dir}/{$name}.jpg", 80);

                return self::DIRECTORY."/{$name}.jpg";
            }
        }

        $ext = image_type_to_extension($info[2], false);
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        if (! copy($file, "{$dir}/{$name}.{$ext}")) {
            throw new RuntimeException('Could not store the photo.');
        }

        return self::DIRECTORY."/{$name}.{$ext}";
    }
}
