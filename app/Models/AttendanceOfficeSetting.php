<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Area presensi yang diaktifkan PJ/admin dari aplikasi mobile. Hanya ada satu
 * baris; lihat MobileAttendanceLocation untuk kapan baris ini menggantikan .env.
 */
class AttendanceOfficeSetting extends Model
{
    public const DEFAULT_NAME = 'Kantor Pusat DKP Provinsi Jawa Timur';

    public const MIN_RADIUS_METERS = 1;

    public const MAX_RADIUS_METERS = 100;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'radius_meters' => 'integer',
            'activated_at' => 'immutable_datetime',
        ];
    }

    /** Nilai yang dicatat di riwayat perubahan. */
    public function auditValues(): array
    {
        return [
            'name' => $this->name,
            'address' => $this->address,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'radius_meters' => $this->radius_meters,
            'activated_at' => $this->activated_at?->utc()->toIso8601String(),
            'activated_by' => $this->activated_by,
        ];
    }
}
