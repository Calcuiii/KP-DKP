<?php

namespace App\Services;

use App\Models\ParticipantApplication;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Daftar peserta magang dan status presensinya untuk satu tanggal (Asia/Jakarta).
 * Status dihitung di server: onTime, late, permission (izin/sakit tercatat
 * dan belum presensi masuk), notCheckedIn.
 */
final class MobileAttendanceRoster
{
    public function __construct(private MobileLeaveRequests $leaves, private MobileAttendanceSchedule $schedule) {}

    public const ZONE = 'Asia/Jakarta';

    private const ACTIVITIES = [ParticipantApplication::SERVICE_MAGANG_PKL => 'Magang / PKL'];

    /** @return list<array<string, mixed>> */
    public function forDate(string $day): array
    {
        $records = DB::table('mobile_attendances')->where('date', $day)->get()->keyBy('application_id');
        $leaves = $this->leaves->coveringDay($day);

        return ParticipantApplication::query()->with('participant')
            ->where('service_type', ParticipantApplication::SERVICE_MAGANG_PKL)
            ->where(fn ($query) => $query->where('decision', 'accepted')->orWhereIn('id', $records->keys()))
            ->get()
            // Catatan yang sudah tersimpan selalu tampil, walau status peserta sudah berubah.
            ->filter(fn (ParticipantApplication $application) => $application->participant !== null
                && ($records->has($application->id) || $this->activeOn($application, $day)))
            ->map(fn (ParticipantApplication $application) => $this->row(
                $application, $records->get($application->id), leave: $leaves->get($application->id),
            ))
            ->sortBy(fn (array $row) => mb_strtolower($row['name']).'#'.$row['id'])
            ->values()
            ->all();
    }

    public function find(int $applicationId, string $day): ?array
    {
        $application = ParticipantApplication::query()->with('participant')
            ->where('service_type', ParticipantApplication::SERVICE_MAGANG_PKL)->find($applicationId);
        $record = DB::table('mobile_attendances')->where(['application_id' => $applicationId, 'date' => $day])->first();
        if ($application === null || $application->participant === null
            || ($application->decision !== 'accepted' && $record === null)) {
            return null;
        }

        $leave = DB::table('mobile_leave_requests')->where('application_id', $applicationId)
            ->where('start_date', '<=', $day)->where('end_date', '>=', $day)->first();

        return $this->row($application, $record, withLocation: true, leave: $leave) + [
            'phone' => $application->participant->phone ?: null,
            'periodStatus' => $this->periodStatus($application),
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    public function summary(array $rows): array
    {
        $count = fn (string $status) => count(array_filter($rows, fn (array $row) => $row['status'] === $status));

        return [
            'total' => count($rows),
            'checkedIn' => $count('onTime') + $count('late'),
            'onTime' => $count('onTime'),
            'late' => $count('late'),
            'notCheckedIn' => $count('notCheckedIn'),
            'permission' => $count('permission'),
        ];
    }

    public function deadline(): string
    {
        return $this->schedule->current()['checkInDeadline'];
    }

    public function activeOn(ParticipantApplication $application, string $day): bool
    {
        [$start, $end] = $this->period($application);
        if ($application->decision !== 'accepted' || $application->attendance_active === false
            || $start === null || $end === null || $day < $start || $day > $end) {
            return false;
        }

        return $application->completed_at === null
            || $application->completed_at->copy()->timezone(self::ZONE)->toDateString() >= $day;
    }

    private function row(
        ParticipantApplication $application, ?object $record, bool $withLocation = false, ?object $leave = null,
    ): array
    {
        $participant = $application->participant;
        [$start, $end] = $this->period($application);
        $in = $record ? json_decode($record->check_in, true, flags: JSON_THROW_ON_ERROR) : null;
        $out = $record?->check_out ? json_decode($record->check_out, true, flags: JSON_THROW_ON_ERROR) : null;

        return [
            'id' => (string) $application->id,
            'name' => $participant->name,
            'email' => mb_strtolower(trim($participant->email)),
            'institution' => $participant->institution ?: null,
            'activity' => self::ACTIVITIES[$application->service_type] ?? $application->service_type,
            'startDate' => $start,
            'endDate' => $end,
            'checkIn' => $this->sample($in, $withLocation),
            'checkOut' => $this->sample($out, $withLocation),
            'status' => $in === null && $leave !== null ? 'permission' : $this->status($in),
            'leave' => $leave === null ? null : ['id' => (string) $leave->id, 'type' => $leave->type],
        ];
    }

    private function status(?array $checkIn): string
    {
        if ($checkIn === null) {
            return 'notCheckedIn';
        }

        $deadline = $checkIn['checkInDeadline'] ?? MobileAttendanceSchedule::originalDeadline();

        return CarbonImmutable::parse($checkIn['at'])->timezone(self::ZONE)->format('H:i') > $deadline
            ? 'late' : 'onTime';
    }

    private function sample(?array $sample, bool $withLocation): ?array
    {
        if ($sample === null) {
            return null;
        }
        if (! $withLocation) {
            return ['at' => $sample['at']];
        }

        return [
            'at' => $sample['at'],
            'latitude' => $sample['latitude'] ?? null,
            'longitude' => $sample['longitude'] ?? null,
            'accuracy' => $sample['accuracy'] ?? null,
            'distanceMeters' => isset($sample['distanceMeters']) ? round($sample['distanceMeters'], 1) : null,
        ];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function period(ParticipantApplication $application): array
    {
        return [
            $application->official_started_at?->copy()->timezone(self::ZONE)->toDateString(),
            $application->official_ended_at?->copy()->timezone(self::ZONE)->toDateString(),
        ];
    }

    private function periodStatus(ParticipantApplication $application): string
    {
        [$start, $end] = $this->period($application);
        $today = CarbonImmutable::now(self::ZONE)->toDateString();

        return match (true) {
            $application->completed_at !== null => 'completed',
            $start === null || $end === null => 'unknown',
            $today < $start => 'upcoming',
            $today > $end => 'ended',
            default => 'ongoing',
        };
    }
}
