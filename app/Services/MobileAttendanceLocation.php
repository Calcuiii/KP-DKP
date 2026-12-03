<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;

final class MobileAttendanceLocation
{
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
            $this->fail('Lokasi kantor belum dikonfigurasi.', 409);
        }
        foreach (['latitude' => [-90, 90], 'longitude' => [-180, 180], 'accuracy' => [0, 10000]] as $field => [$min, $max]) {
            $value = $input[$field] ?? null;
            if ((! is_int($value) && ! is_float($value)) || ! $this->inRange($value, $min, $max)) {
                $this->fail('Bukti lokasi tidak lengkap atau tidak valid.', 422);
            }
        }
        $mocked = $input['isMocked'] ?? null;
        $capturedAt = $input['capturedAt'] ?? null;
        if (! is_bool($mocked) || ! is_int($capturedAt) || $capturedAt < 0) {
            $this->fail('Bukti lokasi tidak lengkap atau tidak valid.', 422);
        }

        $age = $now->getTimestampMs() - $capturedAt;
        if ($age < -15000 || $age > 60000) {
            $this->fail('Bukti lokasi sudah usang atau waktu perangkat tidak sesuai. Ambil lokasi kembali.', 422);
        }
        if ($mocked) {
            $this->fail('Perangkat melaporkan indikasi mock location.', 403);
        }
        if ($input['accuracy'] > $office['maxAccuracyMeters']) {
            $this->fail('Akurasi lokasi belum memadai. Coba di area terbuka.', 422);
        }

        $latitude = $input['latitude'];
        $longitude = $input['longitude'];
        $haversine = sin(deg2rad($latitude - $office['latitude']) / 2) ** 2
            + cos(deg2rad($office['latitude'])) * cos(deg2rad($latitude))
            * sin(deg2rad($longitude - $office['longitude']) / 2) ** 2;
        $distance = 6371000 * 2 * asin(sqrt(min(1, max(0, $haversine))));
        if ($distance > $office['radiusMeters']) {
            $this->fail('Posisi berada di luar area presensi.', 403);
        }

        return [
            'at' => $now->utc()->toIso8601String(),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'accuracy' => $input['accuracy'],
            'isMocked' => $mocked,
            'distanceMeters' => $distance,
        ];
    }

    private function inRange(mixed $value, float $min, float $max): bool
    {
        return is_numeric($value) && is_finite((float) $value) && $value >= $min && $value <= $max;
    }

    private function fail(string $message, int $status): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], $status));
    }
}
