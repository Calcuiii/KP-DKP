<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ParticipantApplicationDocument extends Model
{
    public const TYPE_GUESTBOOK = 'guestbook_proof';

    public const TYPE_REQUEST_LETTER = 'request_letter';

    public const TYPE_ETHICS_APPROVAL = 'ethics_approval';

    public const TYPE_WOPPS_FORM_PROOF = 'wopps_form_proof';

    public const TYPE_INTERNSHIP_FORM_PROOF = 'internship_form_proof';

    public const REVIEW_SUBMITTED = 'submitted';

    public const REVIEW_REVISION = 'revision_required';

    public const REVIEW_APPROVED = 'approved';

    public const REVIEWABLE_TYPES = [self::TYPE_REQUEST_LETTER, self::TYPE_ETHICS_APPROVAL];

    protected $fillable = [
        'letter_institution',
        'letter_group_key',
        'type',
        'version',
        'file_path',
        'original_name',
        'mime_type',
        'file_size',

        'review_status',
        'review_notes',
        'reviewed_at',

        'automated_check_status',
        'automated_check_results',
        'automated_checked_at',

        /*
        |--------------------------------------------------------------------------
        | Status kelayakan sertifikat
        |--------------------------------------------------------------------------
        */
        'certificate_eligible',
    ];

    public static function letterGroupKey(
        string $institution,
        string $fileHash
    ): string {
        $normalize = fn (string $value): string => mb_strtolower(
            preg_replace(
                '/\s+/u',
                ' ',
                trim($value)
            )
        );

        return hash(
            'sha256',
            json_encode(
                [
                    'file-v1',
                    $normalize($institution),
                    $fileHash,
                ],
                JSON_UNESCAPED_UNICODE
            )
        );
    }

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',

            'automated_checked_at' => 'datetime',

            'automated_check_results' => 'array',

            /*
            |--------------------------------------------------------------------------
            | true  = surat mencantumkan permintaan sertifikat
            | false = surat tidak mencantumkan permintaan sertifikat
            | null  = belum diperiksa / belum ditentukan
            |--------------------------------------------------------------------------
            */
            'certificate_eligible' => 'boolean',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(
            ParticipantApplication::class,
            'participant_application_id'
        );
    }

    public function scopeAwaitingManualReview(Builder $query): Builder
    {
        return $query->whereIn('type', self::REVIEWABLE_TYPES)
            ->where(fn (Builder $status) => $status->whereNull('review_status')
                ->orWhereNotIn('review_status', [self::REVIEW_APPROVED, self::REVIEW_REVISION]))
            ->whereHas('application', fn (Builder $application) => $application
                ->whereNull(['decision', 'completed_at', 'google_form_confirmed_at']))
            ->whereNotExists(fn ($newer) => $newer->selectRaw('1')
                ->from('participant_application_documents as newer')
                ->whereColumn('newer.participant_application_id', 'participant_application_documents.participant_application_id')
                ->whereColumn('newer.type', 'participant_application_documents.type')
                ->whereColumn('newer.version', '>', 'participant_application_documents.version'));
    }

    public function canBeReplaced(): bool
    {
        return $this->review_status !== self::REVIEW_APPROVED
            && ($this->review_status === self::REVIEW_REVISION
                || in_array($this->automated_check_status, ['needs_revision', 'unreadable'], true));
    }
}
