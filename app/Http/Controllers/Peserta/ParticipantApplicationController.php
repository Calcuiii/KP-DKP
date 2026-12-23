<?php

namespace App\Http\Controllers\Peserta;

use App\Http\Controllers\Controller;
use App\Http\Requests\Peserta\SaveParticipantApplicationRequest;
use App\Http\Requests\Peserta\UploadEthicsApprovalRequest;
use App\Http\Requests\Peserta\UploadGuestbookProofRequest;
use App\Http\Requests\Peserta\UploadInternshipFormProofRequest;
use App\Http\Requests\Peserta\UploadRequestLetterRequest;
use App\Http\Requests\Peserta\UploadWoppsFormProofRequest;
use App\Models\Participant;
use App\Models\ParticipantApplication;
use App\Models\ParticipantApplicationDocument;
use App\Models\User;
use App\Notifications\DocumentAutomatedCheckPassed;
use App\Notifications\InternshipFormSubmitted;
use App\Notifications\WoppsFormSubmitted;
use App\Services\EthicsApprovalAutomatedChecker;
use App\Services\RequestLetterAutomatedChecker;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class ParticipantApplicationController extends Controller
{
    public function store(SaveParticipantApplicationRequest $request): RedirectResponse
    {
        /** @var Participant $participant */
        $participant = $request->user('peserta');

        $serviceType = $request->validated('service_type');
        $existingApplication = $participant->applications()
            ->where('service_type', $serviceType)
            ->latest()
            ->first();

        if ($existingApplication instanceof ParticipantApplication
            && $existingApplication->status === 'preparation') {
            $existingApplication->update($request->validated());
            $application = $existingApplication;
        } else {
            $application = $participant->applications()->create([
                ...$request->validated(),
                'status' => 'preparation',
            ]);
        }

        $request->session()->put('participant_active_application_id', $application->id);

        return redirect()->route('peserta.dashboard')
            ->with('status', 'Persiapan pengajuan Anda telah disimpan.');
    }

    public function selectApplication(Request $request, ParticipantApplication $application): RedirectResponse
    {
        abort_unless($application->participant_id === $request->user('peserta')?->id, 403);

        $request->session()->put('participant_active_application_id', $application->id);

        return redirect()->route('peserta.dashboard')
            ->with('status', 'Layanan '.$application->serviceLabel().' telah dipilih.');
    }

    public function storeGuestbookProof(UploadGuestbookProofRequest $request): RedirectResponse
    {
        $application = $this->magangApplication($request);
        abort_if($application->decision !== null || $application->completed_at !== null || $application->google_form_confirmed_at !== null, 422, 'Tahap pengajuan ini telah ditutup.');
        abort_if($application->letter_submitted_at !== null || $application->documents()->where('type', ParticipantApplicationDocument::TYPE_REQUEST_LETTER)->exists(), 422);
        $file = $request->file('guestbook_proof');
        $path = $file->store("participant-applications/{$application->id}/guestbook");

        abort_unless(is_string($path), 500, 'Bukti Buku Tamu gagal disimpan.');

        $application->documents()->create([
            'type' => ParticipantApplicationDocument::TYPE_GUESTBOOK,
            'version' => $application->documents()->where('type', ParticipantApplicationDocument::TYPE_GUESTBOOK)->max('version') + 1,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'file_size' => $file->getSize(),
            'review_status' => ParticipantApplicationDocument::REVIEW_SUBMITTED,
        ]);

        $application->update(['guestbook_confirmed_at' => now(), 'status' => 'guestbook_submitted']);

        return back()->with('status', 'Bukti pengisian Buku Tamu berhasil disimpan.');
    }

    public function storeRequestLetter(UploadRequestLetterRequest $request, RequestLetterAutomatedChecker $checker): RedirectResponse
    {
        $document = $this->storeReviewableDocument($request, function (ParticipantApplication $application, ?string &$storedPath) use ($request, $checker): ParticipantApplicationDocument {
            if ($application->service_type === ParticipantApplication::SERVICE_MAGANG_PKL) {
                abort_unless($application->guestbook_confirmed_at !== null, 422, 'Lengkapi bukti Buku Tamu terlebih dahulu.');
            }

            $currentLetter = $application->documents()->where('type', ParticipantApplicationDocument::TYPE_REQUEST_LETTER)->latest('version')->first();
            abort_if($currentLetter && ! $currentLetter->canBeReplaced(), 422, 'Surat ini tidak dapat diunggah ulang.');

            $file = $request->file('request_letter');
            $institution = $request->boolean('shared_letter') ? trim($request->validated('letter_institution')) : null;
            $group = $institution !== null ? ParticipantApplicationDocument::letterGroupKey($institution, hash_file('sha256', $file->getRealPath())) : null;
            if ($group !== null) {
                $reused = ParticipantApplicationDocument::query()->where('letter_group_key', $group)
                    ->whereHas('application', fn ($q) => $q->where('participant_id', $application->participant_id)
                        ->where('id', '!=', $application->id))->exists();
                if ($reused) {
                    throw ValidationException::withMessages(['request_letter' => 'Surat ini sudah dipakai pada pengajuan Anda sebelumnya.']);
                }
            }

            $path = $file->store("participant-applications/{$application->id}/request-letters");
            abort_unless(is_string($path), 500, 'Surat permohonan gagal disimpan.');
            $storedPath = $path;

            $result = $checker->check($path, $request->user('peserta')?->name, $application->service_type);
            $document = $application->documents()->create([
                'letter_institution' => $institution, 'letter_group_key' => $group,
                'type' => ParticipantApplicationDocument::TYPE_REQUEST_LETTER,
                'version' => ($currentLetter?->version ?? 0) + 1,
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? 'application/pdf',
                'file_size' => $file->getSize(),
                'review_status' => ParticipantApplicationDocument::REVIEW_SUBMITTED,
                'automated_check_status' => $result['status'],
                'automated_check_results' => $result,
                'automated_checked_at' => now(),
            ]);
            $application->update([
                'letter_submitted_at' => now(),
                'status' => $document->canBeReplaced() ? 'letter_revision_required' : 'letter_under_review',
            ]);

            return $document;
        });

        $needsCorrection = $document->canBeReplaced();
        if (! $needsCorrection) {
            User::query()
                ->where('role', 'superadmin')
                ->where('status', 'Aktif')
                ->get()
                ->each(fn (User $admin) => $admin->notify(new DocumentAutomatedCheckPassed($document)));
        }

        return back()->with('status', $needsCorrection
            ? 'Pemeriksaan awal selesai. Surat masih memerlukan perbaikan.'
            : 'Pemeriksaan awal selesai. Surat diteruskan untuk verifikasi admin.');
    }

    public function storeInternshipFormProof(UploadInternshipFormProofRequest $request): RedirectResponse
    {
        $application = $this->magangApplication($request);
        abort_if($application->decision !== null || $application->completed_at !== null || $application->google_form_confirmed_at !== null, 422, 'Tahap pengajuan ini telah ditutup.');
        abort_unless($application->requestLetterApproved(), 422, 'Surat permohonan belum dinyatakan lolos.');
        abort_if(
            $application->documents()->where('type', ParticipantApplicationDocument::TYPE_INTERNSHIP_FORM_PROOF)->exists(),
            422,
            'Bukti pengisian Google Form sudah dikirim.'
        );

        $file = $request->file('internship_form_proof');
        $path = $file->store("participant-applications/{$application->id}/internship-form-proofs");
        abort_unless(is_string($path), 500, 'Bukti pengisian Google Form gagal disimpan.');

        $application->documents()->create([
            'type' => ParticipantApplicationDocument::TYPE_INTERNSHIP_FORM_PROOF,
            'version' => 1,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'file_size' => $file->getSize(),
            'review_status' => ParticipantApplicationDocument::REVIEW_SUBMITTED,
        ]);

        $application->update(['google_form_confirmed_at' => now(), 'status' => 'response_pending']);

        /*
        |--------------------------------------------------------------------------
        | Beritahu seluruh admin bahwa peserta ini sudah mengisi Google Form,
        | supaya tim DKP mengecek tabel Surat Balasan dan memeriksa spreadsheet
        | pengisian dari peserta tersebut.
        |--------------------------------------------------------------------------
        */
        User::query()
            ->where('role', 'superadmin')
            ->where('status', 'Aktif')
            ->get()
            ->each(fn (User $admin) => $admin->notify(new InternshipFormSubmitted($application)));

        return back()->with('status', 'Bukti pengisian Google Form berhasil disimpan. Silakan menunggu surat balasan Dinas.');
    }

    public function storeEthicsApproval(UploadEthicsApprovalRequest $request, EthicsApprovalAutomatedChecker $checker): RedirectResponse
    {
        $document = $this->storeReviewableDocument($request, function (ParticipantApplication $application, ?string &$storedPath) use ($request, $checker): ParticipantApplicationDocument {
            abort_unless($application->service_type === ParticipantApplication::SERVICE_WOPPS, 404);
            abort_unless($application->requestLetterApproved(), 422, 'Surat permohonan harus dinyatakan lolos terlebih dahulu.');

            $currentDocument = $application->documents()->where('type', ParticipantApplicationDocument::TYPE_ETHICS_APPROVAL)->latest('version')->first();
            abort_if($currentDocument && ! $currentDocument->canBeReplaced(), 422, 'Dokumen ini tidak dapat diunggah ulang.');

            $file = $request->file('ethics_approval');
            $path = $file->store("participant-applications/{$application->id}/ethics-approvals");
            abort_unless(is_string($path), 500, 'Ethics Approval Statement Letter gagal disimpan.');
            $storedPath = $path;

            $result = $checker->check($path, $request->user('peserta')?->name);
            $document = $application->documents()->create([
                'type' => ParticipantApplicationDocument::TYPE_ETHICS_APPROVAL,
                'version' => ($currentDocument?->version ?? 0) + 1,
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? 'application/pdf',
                'file_size' => $file->getSize(),
                'review_status' => ParticipantApplicationDocument::REVIEW_SUBMITTED,
                'automated_check_status' => $result['status'],
                'automated_check_results' => $result,
                'automated_checked_at' => now(),
            ]);
            $application->update(['status' => $document->canBeReplaced() ? 'ethics_revision_required' : 'ethics_under_review']);

            return $document;
        });

        $needsCorrection = $document->canBeReplaced();
        if (! $needsCorrection) {
            User::query()
                ->where('role', 'superadmin')
                ->where('status', 'Aktif')
                ->get()
                ->each(fn (User $admin) => $admin->notify(new DocumentAutomatedCheckPassed($document)));
        }

        return back()->with('status', $needsCorrection
            ? 'Pemeriksaan Ethics Approval selesai. Dokumen masih memerlukan perbaikan.'
            : 'Pemeriksaan Ethics Approval selesai. Dokumen diteruskan untuk verifikasi admin.');
    }

    public function storeWoppsFormProof(UploadWoppsFormProofRequest $request): RedirectResponse
    {
        $application = $this->participantApplication($request);
        abort_if($application->decision !== null || $application->completed_at !== null || $application->google_form_confirmed_at !== null, 422, 'Tahap pengajuan ini telah ditutup.');
        abort_unless($application->service_type === ParticipantApplication::SERVICE_WOPPS, 404);
        abort_unless($application->ethicsApprovalApproved(), 422, 'Ethics Approval Statement Letter harus disetujui terlebih dahulu.');
        abort_if($application->google_form_confirmed_at !== null, 422, 'Bukti pengisian Form WOPPS sudah dikirim.');

        $file = $request->file('wopps_form_proof');
        $path = $file->store("participant-applications/{$application->id}/wopps-form-proofs");
        abort_unless(is_string($path), 500, 'Bukti pengisian Form WOPPS gagal disimpan.');

        $application->documents()->create([
            'type' => ParticipantApplicationDocument::TYPE_WOPPS_FORM_PROOF,
            'version' => 1,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'file_size' => $file->getSize(),
            'review_status' => ParticipantApplicationDocument::REVIEW_SUBMITTED,
        ]);

        $application->update([
            'google_form_confirmed_at' => now(),
            'status' => 'wopps_form_submitted',
        ]);

        User::query()
            ->where('role', 'superadmin')
            ->where('status', 'Aktif')
            ->get()
            ->each(fn (User $admin) => $admin->notify(new WoppsFormSubmitted($application)));

        return back()->with('status', 'Bukti pengisian Form WOPPS berhasil disimpan. Silakan menunggu tindak lanjut Dinas.');
    }

    public function downloadDocument(Request $request, ParticipantApplicationDocument $document): StreamedResponse
    {
        $participant = $request->user('peserta');
        abort_unless($document->application()->where('participant_id', $participant->id)->exists(), 403);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->download($document->file_path, $document->original_name);
    }

    public function viewDocument(Request $request, ParticipantApplicationDocument $document)
    {
        $participant = $request->user('peserta');
        abort_unless($document->application()->where('participant_id', $participant->id)->exists(), 403);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        $path = Storage::disk('local')->path($document->file_path);

        return response()->file($path, [
            'Content-Type' => $document->mime_type ?? 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.addslashes($document->original_name ?? basename($document->file_path)).'"',
        ]);
    }

    public function downloadResponseLetter(Request $request): StreamedResponse
    {
        /** @var Participant $participant */
        $participant = $request->user('peserta');

        $replyLetter = $this->participantApplication($request)->replyLetter;

        abort_unless($replyLetter && filled($replyLetter->file_path), 404);
        abort_unless(Storage::disk('local')->exists($replyLetter->file_path), 404);

        return Storage::disk('local')->download(
            $replyLetter->file_path,
            $replyLetter->original_name ?? basename($replyLetter->file_path)
        );
    }

    private function storeReviewableDocument(Request $request, Closure $store): ParticipantApplicationDocument
    {
        $applicationId = $this->participantApplication($request)->getKey();
        $storedPath = null;

        try {
            return DB::transaction(function () use ($applicationId, $store, &$storedPath): ParticipantApplicationDocument {
                $application = ParticipantApplication::query()->lockForUpdate()->findOrFail($applicationId);
                abort_if($application->decision !== null || $application->completed_at !== null || $application->google_form_confirmed_at !== null, 422, 'Tahap pengajuan ini telah ditutup.');

                return $store($application, $storedPath);
            });
        } catch (Throwable $error) {
            if ($storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }

            throw $error;
        }
    }

    private function magangApplication(Request $request): ParticipantApplication
    {
        return $this->resolveApplicationForRequest($request, ParticipantApplication::SERVICE_MAGANG_PKL);
    }

    private function participantApplication(Request $request): ParticipantApplication
    {
        return $this->resolveApplicationForRequest($request, null);
    }

    private function resolveApplicationForRequest(Request $request, ?string $expectedServiceType = null): ParticipantApplication
    {
        $participant = $request->user('peserta');
        $applicationId = $request->input('application_id') ?? $request->session()->get('participant_active_application_id');

        $query = $participant->applications();

        if ($applicationId !== null) {
            $query = $query->whereKey($applicationId);
        }

        $application = $query->latest('id')->firstOrFail();

        if ($expectedServiceType !== null) {
            abort_unless($application->service_type === $expectedServiceType, 404);
        }

        return $application;
    }
}
