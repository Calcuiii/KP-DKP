<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class InternshipLocation extends Model
{
    public const QUOTA_AVAILABLE = 'available';
    public const QUOTA_LIMITED = 'limited';
    public const QUOTA_FULL = 'full';
    public const QUOTA_UNAVAILABLE = 'unavailable';
    public const QUOTA_UNKNOWN = 'unknown';

    public const QUOTA_LABELS = [
        self::QUOTA_AVAILABLE => 'Kuota tersedia',
        self::QUOTA_LIMITED => 'Kuota terbatas',
        self::QUOTA_FULL => 'Kuota penuh',
        self::QUOTA_UNAVAILABLE => 'Tidak menerima',
        self::QUOTA_UNKNOWN => 'Belum diperbarui',
    ];

    protected $fillable = ['name', 'quota_status', 'quota_available', 'display_order', 'quota_updated_at'];

    protected function casts(): array
    {
        return ['quota_updated_at' => 'datetime'];
    }

    public function hasOpenQuota(): bool
    {
        return in_array($this->quota_status, [self::QUOTA_AVAILABLE, self::QUOTA_LIMITED], true)
            && ($this->quota_available === null || $this->quota_available > 0);
    }

    public function quotaLabel(): string
    {
        return self::QUOTA_LABELS[$this->quota_status] ?? self::QUOTA_LABELS[self::QUOTA_UNKNOWN];
    }
}
