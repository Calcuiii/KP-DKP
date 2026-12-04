<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Aturan lokasi presensi mobile. Presensi diterima bila akurasi GPS ≤ batas
 * akurasi DAN jarak ke titik kantor ≤ radius. Akurasi diperiksa lebih dulu:
 * bacaan yang belum akurat tidak bisa dipercaya untuk menentukan di dalam atau
 * di luar area. Aplikasi Flutter memakai rumus jarak dan aturan batas yang sama.
 */
final class MobileAttendanceLocation
{
    /** Jari-jari bumi (meter) untuk haversine; sama dengan aplikasi. */
    public const EARTH_RADIUS_METERS = 6371000;

    /** Toleransi galat pembulatan di batas radius (1 mm). Jarak ≤ radius + ini diterima. */
    public const BOUNDARY_TOLERANCE_METERS = 0.001;

    public const MAX_AGE_MS = 60000;

    public const MAX_CLOCK_SKEW_MS = 15000;

    public function office(): ?array
    {
        $office = config('attendance.mobile.office');
        if (! $office['active']
            || ! $this->inRange($office['latitude'], -90, 90)
            || ! $this->inRange($office['longitude'], -180, 180)
            || ! $this->inRange($office['radius_meters'], 1, 5000)
            || ! $this->inRange($office['max_accuracy_meters'], 1, 1000)) {
            return null;
        }

        return [
            'latitude' => (float) $office['latitude'],
            'longitude' => (float) $office['longitude'],
            'radiusMeters' => (float) $office['radius_meters'],
            'maxAccuracyMeters' => (float) $office['max_accuracy_meters'],
        ];
    }

    public function sample(array $input, CarbonImmutable $now): array
    {
        $office = $this->office();
        if ($office === null) {
            $this->fail('Lokasi kantor belum dikonfigurasi.', 409, 'OFFICE_NOT_CONFIGURED');
        }
        foreach (['latitude' => [-90, 90], 'longitude' => [-180, 180], 'accuracy' => [0, 10000]] as $field => [$min, $max]) {
            $value = $input[$field] ?? null;
            if ((! is_int($value) && ! is_float($value)) || ! $this->inRange($value, $min, $max)) {
                $this->fail('Bukti lokasi tidak lengkap atau tidak valid.', 422, 'LOCATION_INVALID');
            }
        }
        $mocked = $input['isMocked'] ?? null;
        $capturedAt = $input['capturedAt'] ?? null;
        if (! is_bool($mocked) || ! is_int($capturedAt) || $capturedAt < 0) {
            $this->fail('Bukti lokasi tidak lengkap atau tidak valid.', 422, 'LOCATION_INVALID');
        }

        $age = $now->getTimestampMs() - $capturedAt;
        if ($age < -self::MAX_CLOCK_SKEW_MS || $age > self::MAX_AGE_MS) {
            $this->fail('Bukti lokasi sudah usang atau waktu perangkat tidak sesuai. Ambil lokasi kembali.', 422, 'LOCATION_STALE');
        }
        if ($mocked) {
            $this->fail('Perangkat melaporkan indikasi mock location.', 403, 'MOCK_LOCATION');
        }

        $accuracy = (float) $input['accuracy'];
        if ($accuracy > $office['maxAccuracyMeters']) {
            $this->fail(sprintf(
                'Akurasi GPS belum cukup (±%d m, batas ±%d m). Tunggu sebentar di area terbuka lalu coba lagi.',
                (int) ceil($accuracy), (int) $office['maxAccuracyMeters'],
            ), 422, 'ACCURACY_INSUFFICIENT');
        }

        $distance = self::distance($input['latitude'], $input['longitude'], $office['latitude'], $office['longitude']);
        if (! self::withinRadius($distance, $office['radiusMeters'])) {
            $this->fail(sprintf(
                'Posisi berada di luar area presensi (%s m dari titik pusat, radius %s m).',
                self::meters($distance), self::meters($office['radiusMeters']),
            ), 403, 'OUTSIDE_AREA');
        }

        return [
            'at' => $now->utc()->toIso8601String(),
            'latitude' => $input['latitude'],
            'longitude' => $input['longitude'],
            'accuracy' => $input['accuracy'],
            'isMocked' => $mocked,
            'distanceMeters' => $distance,
        ];
    }

    /** Jarak haversine dalam meter. */
    public static function distance(float $latitude, float $longitude, float $toLatitude, float $toLongitude): float
    {
        $haversine = sin(deg2rad($latitude - $toLatitude) / 2) ** 2
            + cos(deg2rad($toLatitude)) * cos(deg2rad($latitude))
            * sin(deg2rad($longitude - $toLongitude) / 2) ** 2;

        return self::EARTH_RADIUS_METERS * 2 * asin(sqrt(min(1, max(0, $haversine))));
    }

    public static function withinRadius(float $distance, float $radius): bool
    {
        return $distance <= $radius + self::BOUNDARY_TOLERANCE_METERS;
    }

    private static function meters(float $value): string
    {
        return $value < 10
            ? rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',')
            : (string) (int) round($value);
    }

    private function inRange(mixed $value, float $min, float $max): bool
    {
        return is_numeric($value) && is_finite((float) $value) && $value >= $min && $value <= $max;
    }

    private function fail(string $message, int $status, string $code): never
    {
        throw new HttpResponseException(response()->json(['message' => $message, 'code' => $code], $status));
    }
}
