<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Data izin/sakit dari aplikasi mobile, dipakai bersama oleh API peserta,
 * riwayat, dan monitoring admin. Izin/sakit cukup tercatat, tanpa persetujuan.
 */
final class MobileLeaveRequests
{
    public const TYPES = ['sick', 'permit'];

    public const MAX_DAYS = 14;

    /** Pengajuan milik satu kepesertaan, terbaru dulu. */
    public function forApplication(int $applicationId, int $limit = 50): Collection
    {
        return DB::table('mobile_leave_requests')->where('application_id', $applicationId)
            ->orderByDesc('start_date')->orderByDesc('id')->limit($limit)->get();
    }

    /** Pengajuan yang mencakup tanggal [$day], dikelompokkan per application_id. */
    public function coveringDay(string $day): Collection
    {
        return DB::table('mobile_leave_requests')
            ->where('start_date', '<=', $day)->where('end_date', '>=', $day)
            ->orderBy('id')->get()->keyBy('application_id');
    }

    public function overlaps(int $applicationId, string $start, string $end): bool
    {
        return DB::table('mobile_leave_requests')->where('application_id', $applicationId)
            ->where('start_date', '<=', $end)->where('end_date', '>=', $start)->exists();
    }

    public function checkedInBetween(int $applicationId, string $start, string $end): bool
    {
        return DB::table('mobile_attendances')->where('application_id', $applicationId)
            ->whereBetween('date', [$start, $end])->exists();
    }

    /** Bentuk JSON untuk peserta dan admin. Path lampiran tidak pernah dikirim. */
    public function present(object $row, ?string $participantName = null): array
    {
        return array_filter([
            'id' => (string) $row->id,
            'applicationId' => (string) $row->application_id,
            'name' => $participantName,
            'type' => $row->type,
            'startDate' => $this->date($row->start_date),
            'endDate' => $this->date($row->end_date),
            'days' => $this->days($row->start_date, $row->end_date),
            'reason' => $row->reason,
            'note' => $row->note,
            'attachment' => $row->attachment_path === null ? null : [
                'mime' => $row->attachment_mime,
                'size' => (int) $row->attachment_size,
            ],
            'seen' => $row->seen_at !== null,
            'submittedAt' => CarbonImmutable::parse($row->created_at, 'UTC')->toIso8601ZuluString(),
        ], fn ($value, $key) => $value !== null || in_array($key, ['reason', 'note', 'attachment'], true), ARRAY_FILTER_USE_BOTH);
    }

    private function date(string $value): string
    {
        return substr($value, 0, 10);
    }

    private function days(string $start, string $end): int
    {
        return CarbonImmutable::parse($this->date($start))->diffInDays(CarbonImmutable::parse($this->date($end))) + 1;
    }
}
