<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppRelease extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const PLATFORM_ANDROID = 'android';

    public const PLATFORM_IOS = 'ios';

    public const PLATFORM_PWA = 'pwa';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'platform',
        'version_name',
        'version_code',
        'release_date',
        'storage_disk',
        'file_path',
        'original_filename',
        'external_url',
        'file_size_bytes',
        'sha256_checksum',
        'changelog',
        'min_os_version',
        'min_supported_version_code',
        'min_supported_version_name',
        'is_mandatory',
        'status',
        'downloads_count',
        'created_by',
        'published_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'release_date' => 'date',
        'version_code' => 'integer',
        'min_supported_version_code' => 'integer',
        'file_size_bytes' => 'integer',
        'downloads_count' => 'integer',
        'is_mandatory' => 'boolean',
        'published_at' => 'datetime',
    ];

    /**
     * Scope published releases.
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    /**
     * Scope releases by platform.
     */
    public function scopeForPlatform(Builder $query, string $platform): Builder
    {
        return $query->where('platform', $platform);
    }

    /**
     * Author/admin who uploaded the release.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Format byte count into a human-readable size string.
     */
    public function formattedFileSize(): string
    {
        $bytes = (int) $this->file_size_bytes;
        if ($bytes <= 0) {
            return 'غير محدد';
        }

        $units = ['B', 'KB', 'MB', 'GB'];
        $power = min((int) floor(log($bytes, 1024)), count($units) - 1);

        return number_format($bytes / (1024 ** $power), $power >= 2 ? 2 : 0).' '.$units[$power];
    }

    /**
     * Resolve the public download URL for this release.
     */
    public function downloadUrl(): string
    {
        if (! empty($this->file_path)) {
            return url('/app/download/'.$this->id);
        }

        return (string) ($this->external_url ?? '');
    }
}
