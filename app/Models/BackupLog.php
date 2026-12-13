<?php

namespace App\Models;

class BackupLog extends Model
{
    /** A copy on the school's own server. */
    public const LOCAL = 'local';

    /** A copy that left the server (another machine, a download, a USB drive). */
    public const OFFSITE = 'offsite';

    public const COPIES = [self::LOCAL, self::OFFSITE];

    protected $guarded = [];

    protected $casts = [
        'size_bytes' => 'integer',
    ];

    public function triggeredBy()
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    /** The newest successful backup, of one kind of copy or of any. */
    public static function lastSuccessful(?string $copy = null): ?self
    {
        return static::where('status', 'success')
            ->when($copy, fn ($q) => $q->where('copy', $copy))
            ->latest()
            ->latest('id')
            ->first();
    }

    public static function isOverdue(int $days = 7, ?string $copy = null): bool
    {
        $last = static::lastSuccessful($copy);

        if (!$last) {
            return true;
        }

        return $last->created_at->diffInDays(now()) >= $days;
    }

    /**
     * Record a successful backup.
     * Called by whatever backup mechanism the school uses. $copy is LOCAL or
     * OFFSITE; callers older than the column leave it out and count as local.
     */
    public static function recordSuccess(string $method, string $destination, ?int $sizeBytes = null, ?string $filePath = null, ?int $triggeredBy = null, string $copy = self::LOCAL): self
    {
        return static::create([
            'method' => $method,
            'destination' => $destination,
            'copy' => $copy,
            'status' => 'success',
            'size_bytes' => $sizeBytes,
            'file_path' => $filePath,
            'triggered_by' => $triggeredBy,
        ]);
    }

    /**
     * Record a failed backup.
     */
    public static function recordFailure(string $method, string $destination, string $error, ?int $triggeredBy = null, string $copy = self::LOCAL): self
    {
        return static::create([
            'method' => $method,
            'destination' => $destination,
            'copy' => $copy,
            'status' => 'failed',
            'error' => $error,
            'triggered_by' => $triggeredBy,
        ]);
    }

    public function humanSize(): string
    {
        if (!$this->size_bytes) return '—';
        if ($this->size_bytes < 1024 * 1024) return round($this->size_bytes / 1024) . ' KB';
        return round($this->size_bytes / 1024 / 1024, 1) . ' MB';
    }
}
