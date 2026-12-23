<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ParticipantApplication;
use App\Models\ParticipantApplicationDocument;
use App\Notifications\DocumentReviewUpdated;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentReviewController extends Controller
{
    /**
     * Daftar dokumen yang perlu diperiksa admin.
     */
    public function index(Request $request): View
    {
        $serviceType = $request->query('service_type') === ParticipantApplication::SERVICE_WOPPS
            ? ParticipantApplication::SERVICE_WOPPS
            : ParticipantApplication::SERVICE_MAGANG_PKL;
        $documents = ParticipantApplicationDocument::query()
            ->whereIn('type', ParticipantApplicationDocument::REVIEWABLE_TYPES)
            ->whereHas('application', fn ($query) => $query->where('service_type', $serviceType))
            ->with([
                'application.participant',
            ])
            ->latest()
            ->paginate(10)
            ->appends(['service_type' => $serviceType]);
        $reviewableDocumentIds = ParticipantApplicationDocument::awaitingManualReview()
            ->whereKey($documents->getCollection()->modelKeys())
            ->pluck('id')->flip();

        return view(
            'pages.admin.pemeriksaan-dokumen.index',
            compact('documents', 'serviceType', 'reviewableDocumentIds')
        );
    }

    /**
     * Menampilkan detail dokumen yang akan diperiksa.
     */
    public function show(
        ParticipantApplicationDocument $document
    ): View {
        abort_unless(
            in_array(
                $document->type,
                ParticipantApplicationDocument::REVIEWABLE_TYPES,
                true
            ),
            404
        );

        $document->load([
            'application.participant',
        ]);
        $canReview = ParticipantApplicationDocument::awaitingManualReview()->whereKey($document->getKey())->exists();

        $relatedLetters = ParticipantApplicationDocument::query()
            ->where(
                'type',
                ParticipantApplicationDocument::TYPE_REQUEST_LETTER
            )
            ->where(
                'letter_group_key',
                $document->letter_group_key
            )
            ->whereNotNull('letter_group_key')
            ->whereHas(
                'application',
                fn ($query) => $query->where(
                    'service_type',
                    $document->application->service_type
                )
            )
            ->whereRaw(
                'version = (
                    select max(latest.version)
                    from participant_application_documents as latest
                    where latest.participant_application_id =
                        participant_application_documents.participant_application_id
                    and latest.type =
                        participant_application_documents.type
                )'
            )
            ->with('application.participant')
            ->get();

        return view(
            'pages.admin.pemeriksaan-dokumen.show',
            compact(
                'document',
                'relatedLetters',
                'canReview'
            )
        );
    }

    /** Menyetujui dokumen dan identitas peserta tanpa pemeriksaan permintaan sertifikat. */
    public function approve(
        Request $request,
        ParticipantApplicationDocument $document
    ): RedirectResponse {
        /*
         * Pastikan dokumen memang merupakan dokumen
         * yang boleh diperiksa oleh admin.
         */
        abort_unless(
            in_array(
                $document->type,
                ParticipantApplicationDocument::REVIEWABLE_TYPES,
                true
            ),
            404
        );

        $validated = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:2000'],
            'participant_identity_confirmed' => $document->letter_group_key
                ? ['accepted'] : ['sometimes', 'accepted'],
        ]);
        $this->recordReview($document, ParticipantApplicationDocument::REVIEW_APPROVED, $validated['review_notes'] ?? null);

        /*
         * Kembali ke halaman pemeriksaan dokumen.
         */
        return redirect()
            ->route(
                'admin.pemeriksaan-dokumen.show',
                $document
            )
            ->with(
                'success',
                'Surat berhasil disetujui.'
            );
    }

    /**
     * Admin meminta peserta memperbaiki dokumen.
     */
    public function revision(
        Request $request,
        ParticipantApplicationDocument $document
    ): RedirectResponse {
        /*
         * Pastikan dokumen dapat diperiksa.
         */
        abort_unless(
            in_array(
                $document->type,
                ParticipantApplicationDocument::REVIEWABLE_TYPES,
                true
            ),
            404
        );

        /*
         * Catatan perbaikan wajib diisi.
         */
        $validated = $request->validate(
            [
                'review_notes' => [
                    'required',
                    'string',
                    'max:2000',
                ],
            ],
            [
                'review_notes.required' => 'Catatan perbaikan wajib diisi.',
            ]
        );

        $this->recordReview($document, ParticipantApplicationDocument::REVIEW_REVISION, $validated['review_notes']);

        return redirect()
            ->route(
                'admin.pemeriksaan-dokumen.show',
                $document
            )
            ->with(
                'success',
                'Permintaan perbaikan berhasil dikirim kepada peserta.'
            );
    }

    public function preview(
        ParticipantApplicationDocument $document
    ) {
        abort_unless(
            in_array($document->type, ParticipantApplicationDocument::REVIEWABLE_TYPES, true),
            404
        );

        abort_unless(
            Storage::disk('local')->exists($document->file_path),
            404
        );

        $path = Storage::disk('local')->path($document->file_path);

        return response()->file($path, [
            'Content-Type' => $document->mime_type ?? 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.
                addslashes(
                    $document->original_name
                    ?? basename($document->file_path)
                ).
                '"',
        ]);
    }

    public function download(
        ParticipantApplicationDocument $document
    ): StreamedResponse {
        abort_unless(
            in_array($document->type, ParticipantApplicationDocument::REVIEWABLE_TYPES, true),
            404
        );

        abort_unless(
            Storage::disk('local')->exists($document->file_path),
            404
        );

        return Storage::disk('local')->download(
            $document->file_path,
            $document->original_name
        );
    }

    private function recordReview(ParticipantApplicationDocument $document, string $decision, ?string $notes): void
    {
        DB::transaction(function () use ($document, $decision, $notes): void {
            $application = $document->application()->lockForUpdate()->firstOrFail();
            abort_unless(
                ParticipantApplicationDocument::awaitingManualReview()->whereKey($document->getKey())->exists(),
                422,
                'Dokumen ini sudah diputuskan, digantikan versi terbaru, atau tahap pemeriksaannya ditutup.'
            );

            $approved = $decision === ParticipantApplicationDocument::REVIEW_APPROVED;
            $stage = $document->type === ParticipantApplicationDocument::TYPE_ETHICS_APPROVAL ? 'ethics' : 'letter';
            $document->update([
                'review_status' => $decision,
                'review_notes' => $notes,
                'reviewed_at' => now(),
                ...($approved ? ['certificate_eligible' => null] : []),
            ]);
            $application->update([
                'status' => $stage.($approved ? '_approved' : '_revision_required'),
                ...($approved ? ['certificate_follow_up_choice' => null, 'certificate_follow_up_at' => null] : []),
            ]);
        });

        $this->notifyParticipant($document, $decision);
    }

    /**
     * Mengirim notifikasi hasil pemeriksaan kepada peserta.
     */
    private function notifyParticipant(
        ParticipantApplicationDocument $document,
        string $decision
    ): void {
        /*
         * Pastikan relasi application dan participant
         * sudah tersedia.
         */
        $document->loadMissing(
            'application.participant'
        );

        /*
         * Kirim notifikasi kepada peserta.
         */
        $document->application->participant->notify(
            new DocumentReviewUpdated(
                $document,
                $decision
            )
        );
    }
}
