<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesMobileSession;
use App\Http\Controllers\Controller;
use App\Models\AttendanceOfficeSetting;
use App\Models\User;
use App\Services\MobileAttendanceLocation;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Pengaturan Area Presensi oleh PJ/admin dari aplikasi mobile.
 *
 * Hanya ada satu area aktif. Admin mengirim alamat, titik, dan radius dari layar
 * Tinjau Perubahan; area itu langsung berlaku dalam satu transaksi dan nilai
 * lamanya dicatat di attendance_office_setting_logs.
 */
final class MobileAdminOfficeController extends Controller
{
    use ResolvesMobileSession;

    public function __construct(private MobileAttendanceLocation $location) {}

    public function show(Request $request): JsonResponse
    {
        $this->admin($request);

        return response()->json($this->state());
    }

    public function activate(Request $request): JsonResponse
    {
        $admin = $this->admin($request);
        $min = AttendanceOfficeSetting::MIN_RADIUS_METERS;
        $max = AttendanceOfficeSetting::MAX_RADIUS_METERS;
        $input = Validator::make($request->all(), [
            'name' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radiusMeters' => ['required', 'integer', "between:$min,$max"],
        ], [
            'radiusMeters.required' => "Isi radius $min sampai $max meter.",
            'radiusMeters.integer' => "Isi radius $min sampai $max meter.",
            'radiusMeters.between' => "Isi radius $min sampai $max meter.",
            'address.max' => 'Alamat kantor maksimal 255 karakter.',
        ])->validate();
        if ((float) $input['latitude'] === 0.0 && (float) $input['longitude'] === 0.0) {
            $this->fail('Titik acuan presensi belum dipilih.', 422, 'OFFICE_INVALID');
        }
        if ($this->location->maxAccuracy() === null) {
            // Tanpa batas akurasi, area baru tidak dapat dipakai untuk presensi.
            $this->fail(
                'Batas akurasi GPS di server belum diatur (ATTENDANCE_OFFICE_MAX_ACCURACY_METERS).',
                409,
                'OFFICE_ACCURACY_MISSING',
            );
        }

        DB::transaction(function () use ($input, $admin): void {
            $previous = $this->location->current();
            $setting = AttendanceOfficeSetting::query()->lockForUpdate()->orderBy('id')->first();
            $old = $setting?->auditValues() ?? $this->envAudit($previous['office']);
            $setting ??= new AttendanceOfficeSetting;
            $name = trim((string) ($input['name'] ?? ''));
            $address = trim((string) ($input['address'] ?? ''));
            $setting->fill([
                'name' => $name !== '' ? $name : ($setting->name ?? AttendanceOfficeSetting::DEFAULT_NAME),
                'address' => $address !== '' ? $address : null,
                'latitude' => round((float) $input['latitude'], 7),
                'longitude' => round((float) $input['longitude'], 7),
                'radius_meters' => (int) $input['radiusMeters'],
                'activated_at' => CarbonImmutable::now(),
                'activated_by' => $admin->id,
            ])->save();

            DB::table('attendance_office_setting_logs')->insert([
                'setting_id' => $setting->id,
                'user_id' => $admin->id,
                'action' => 'activate',
                'old_values' => $old === null ? null : json_encode($old, JSON_THROW_ON_ERROR),
                'new_values' => json_encode($setting->fresh()->auditValues(), JSON_THROW_ON_ERROR),
                'created_at' => CarbonImmutable::now(),
            ]);
        });

        return response()->json($this->state());
    }

    private function state(): array
    {
        $current = $this->location->current();
        $setting = $current['setting'];

        return [
            'source' => $current['source'],
            'office' => $current['office'],
            'activatedAt' => $setting?->activated_at?->utc()->toIso8601String(),
            'activatedBy' => $setting?->activated_by === null
                ? null
                : User::query()->whereKey($setting->activated_by)->value('name'),
            'radiusLimits' => [
                'min' => AttendanceOfficeSetting::MIN_RADIUS_METERS,
                'max' => AttendanceOfficeSetting::MAX_RADIUS_METERS,
            ],
        ];
    }

    /** Nilai area .env yang digantikan pada pengaktifan pertama. */
    private function envAudit(?array $office): ?array
    {
        return $office === null ? null : [
            'source' => 'env',
            'latitude' => $office['latitude'],
            'longitude' => $office['longitude'],
            'radius_meters' => $office['radiusMeters'],
        ];
    }

    private function admin(Request $request): User
    {
        $actor = $this->actor($request);
        if (! $actor instanceof User) {
            $this->fail('Halaman ini hanya untuk akun PJ/admin.', 403);
        }

        return $actor;
    }
}
