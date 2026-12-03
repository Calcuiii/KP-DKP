<?php

namespace App\Services;

use App\Models\Participant;
use App\Models\ParticipantApplication;
use Illuminate\Http\Exceptions\HttpResponseException;

final class AttendanceParticipantLookup
{
    public function byEmail(string $email): array
    {
        // Some existing registrations preserve uppercase letters.
        $participants = Participant::query()->whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();
        if ($participants->isEmpty()) {
            $this->fail('PARTICIPANT_NOT_FOUND', 'Participant not found.', 404);
        }
        if ($participants->count() !== 1) {
            $this->fail('AMBIGUOUS_PARTICIPANT', 'Multiple participants match this email.', 409);
        }

        return $this->forParticipant($participants->first());
    }

    public function forParticipant(Participant $participant, bool $allowUnsetActivity = false): array
    {
        $applications = $participant->applications()->where('service_type', ParticipantApplication::SERVICE_MAGANG_PKL)
            ->limit(2)->get();
        if ($applications->isEmpty()) {
            $this->fail('INTERNSHIP_APPLICATION_NOT_FOUND', 'No internship application found.', 404);
        }
        if ($applications->count() !== 1) {
            $this->fail('AMBIGUOUS_APPLICATION', 'Multiple internship applications require an explicit selection rule.', 409);
        }
        $application = $applications->first();
        $status = match ($application->decision) {
            'accepted' => 'accepted',
            'rejected' => 'rejected',
            null, '' => 'pending',
            default => null,
        };
        if ($status === null) {
            $this->fail('UNSUPPORTED_DECISION', 'The official admission decision is not recognized.', 409);
        }
        $attendanceActive = $application->attendance_active ?? ($allowUnsetActivity ? true : null);
        if (! $participant->name || $attendanceActive === null
            || ! $application->official_started_at || ! $application->official_ended_at) {
            $this->fail('PARTICIPANT_DATA_INCOMPLETE', 'Official identity, activity decision or period is incomplete.', 409);
        }
        $start = $application->official_started_at->copy()->timezone('Asia/Jakarta')->toDateString();
        $end = $application->official_ended_at->copy()->timezone('Asia/Jakarta')->toDateString();
        if ($end < $start) {
            $this->fail('INVALID_PERIOD', 'The official end date precedes the start date.', 409);
        }

        return [
            'id' => (string) $application->id,
            'email' => mb_strtolower(trim($participant->email)),
            'full_name' => $participant->name,
            'status' => $status,
            'is_active' => $status === 'accepted' && $attendanceActive && $application->completed_at === null,
            'start_date' => $start,
            'end_date' => $end,
        ];
    }

    private function fail(string $code, string $message, int $status): never
    {
        throw new HttpResponseException(
            response()->json(['error' => compact('code', 'message')], $status)->header('Cache-Control', 'no-store')
        );
    }
}
