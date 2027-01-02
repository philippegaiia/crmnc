<?php

namespace App\Models;

use App\Enums\DocumentAccessLevel;
use App\Enums\DocumentControlStatus;
use App\Enums\DocumentType;
use App\Enums\IngredientReviewStatus;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * @property int $documentable_id
 * @property class-string<Model> $documentable_type
 * @property DocumentType $type
 */
#[Fillable([
    'type',
    'file_path',
    'original_name',
    'version',
    'received_date',
    'issuer',
    'valid_from',
    'valid_until',
    'control_status',
    'verified_by',
    'verified_at',
    'replaces_id',
    'access_level',
])]
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    protected $attributes = [
        'version' => 1,
        'control_status' => DocumentControlStatus::Received->value,
        'access_level' => DocumentAccessLevel::Adherent->value,
    ];

    /** @return MorphTo<Model, $this> */
    public function documentable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<User, $this> */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** @return BelongsTo<Document, $this> */
    public function replacedDocument(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    /**
     * Leave out documents replaced explicitly, or by one of the same kind and issuer, for the same record, that is valid longer.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function scopeNotReplaced(Builder $query): Builder
    {
        return $query->whereNotExists(fn (QueryBuilder $newer): QueryBuilder => $newer
            ->from('documents', 'newer')
            ->whereColumn('newer.documentable_type', 'documents.documentable_type')
            ->whereColumn('newer.documentable_id', 'documents.documentable_id')
            ->where(fn (QueryBuilder $replacing): QueryBuilder => $replacing
                ->whereColumn('newer.replaces_id', 'documents.id')
                ->orWhere(fn (QueryBuilder $longer): QueryBuilder => $longer
                    ->whereColumn('newer.type', 'documents.type')
                    ->whereRaw("COALESCE(newer.issuer, '') = COALESCE(documents.issuer, '')")
                    ->whereColumn('newer.valid_until', '>', 'documents.valid_until')
                    ->where('newer.control_status', '!=', DocumentControlStatus::Refused))));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'received_date' => 'date',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'control_status' => DocumentControlStatus::class,
            'verified_at' => 'datetime',
            'access_level' => DocumentAccessLevel::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Document $document): void {
            if (self::isAttestationOwner($document->documentable_type)
                && self::query()->where('documentable_type', $document->documentable_type)->where('documentable_id', $document->documentable_id)->exists()) {
                self::refuseAttestationChange();
            }

            if ($document->belongsToPendingIngredientReview($document->documentable_type, $document->documentable_id)) {
                throw ValidationException::withMessages([
                    'documents' => 'Les documents soumis ne peuvent pas être modifiés pendant la revue.',
                ]);
            }

            $disk = Storage::disk('local');

            if (! $disk->exists($document->file_path)) {
                throw ValidationException::withMessages([
                    'file_path' => 'Le fichier privé associé au document est introuvable.',
                ]);
            }

            $mimeType = $disk->mimeType($document->file_path);

            if ($mimeType === false) {
                throw ValidationException::withMessages([
                    'file_path' => 'Le type MIME du document ne peut pas être déterminé.',
                ]);
            }

            $fileSize = $disk->size($document->file_path);

            if ($fileSize < 0) {
                throw ValidationException::withMessages([
                    'file_path' => 'La taille du document ne peut pas être déterminée.',
                ]);
            }

            $document->mime_type = $mimeType;
            $document->size = $fileSize;
            $checksum = hash_file('sha256', $disk->path($document->file_path));

            if ($checksum === false) {
                throw ValidationException::withMessages([
                    'file_path' => "L'empreinte du document ne peut pas être calculée.",
                ]);
            }

            $document->sha256 = $checksum;
        });

        static::updating(function (Document $document): void {
            if (self::isAttestationOwner($document->getRawOriginal('documentable_type')) || self::isAttestationOwner($document->documentable_type)) {
                self::refuseAttestationChange();
            }

            if ($document->isDirty(['documentable_type', 'documentable_id'])
                && $document->belongsToPendingIngredientReview(
                    $document->documentable_type,
                    $document->documentable_id,
                )) {
                throw ValidationException::withMessages([
                    'documents' => 'Les documents soumis ne peuvent pas être modifiés pendant la revue.',
                ]);
            }

            if ($document->isDirty([
                'documentable_type',
                'documentable_id',
                'type',
                'file_path',
                'original_name',
                'issuer',
                'valid_from',
                'valid_until',
                'replaces_id',
                'access_level',
            ]) && $document->belongsToPendingIngredientReview(
                $document->getRawOriginal('documentable_type'),
                $document->getRawOriginal('documentable_id'),
            )) {
                throw ValidationException::withMessages([
                    'documents' => 'Les documents soumis ne peuvent pas être modifiés pendant la revue.',
                ]);
            }

            if ($document->isReviewed()
                && array_diff(array_keys($document->getDirty()), [
                    'control_status',
                    'verified_by',
                    'verified_at',
                ]) !== []) {
                throw ValidationException::withMessages([
                    'documents' => 'Un document examiné ne peut pas être modifié ; ajoutez un nouveau document.',
                ]);
            }
        });

        static::deleting(function (Document $document): void {
            if (self::isAttestationOwner($document->getRawOriginal('documentable_type'))) {
                self::refuseAttestationChange();
            }

            if ($document->belongsToPendingIngredientReview(
                $document->getRawOriginal('documentable_type'),
                $document->getRawOriginal('documentable_id'),
            )) {
                throw ValidationException::withMessages([
                    'documents' => 'Les documents soumis ne peuvent pas être supprimés pendant la revue.',
                ]);
            }

            if ($document->isReviewed()) {
                throw ValidationException::withMessages([
                    'documents' => 'Un document examiné ne peut pas être supprimé.',
                ]);
            }
        });
    }

    /**
     * Determine whether this document's saved row belongs to a submitted ingredient review snapshot.
     *
     * Uses the persisted owner keys so that reassigning the document in memory cannot bypass the guard.
     */
    public function isReviewed(): bool
    {
        if (! $this->exists) {
            return false;
        }

        $ownerType = $this->getRawOriginal('documentable_type');
        $ownerId = $this->getRawOriginal('documentable_id');

        if (! self::isLabIngredientOwner($ownerType, $ownerId)) {
            return false;
        }

        return in_array($this->getKey(), LabIngredient::reviewedDocumentIdsFor((int) $ownerId), true);
    }

    private function belongsToPendingIngredientReview(mixed $ownerType, mixed $ownerId): bool
    {
        if (! self::isLabIngredientOwner($ownerType, $ownerId)) {
            return false;
        }

        return IngredientReview::query()
            ->where('lab_ingredient_id', $ownerId)
            ->whereIn('status', [
                IngredientReviewStatus::Submitted,
                IngredientReviewStatus::UnderReview,
            ])
            ->exists();
    }

    private static function isAttestationOwner(mixed $ownerType): bool
    {
        return $ownerType === (new Attestation)->getMorphClass();
    }

    private static function refuseAttestationChange(): never
    {
        throw ValidationException::withMessages([
            'documents' => "Le document d'une attestation émise ne peut pas être modifié ni supprimé.",
        ]);
    }

    private static function isLabIngredientOwner(mixed $ownerType, mixed $ownerId): bool
    {
        return $ownerType === (new LabIngredient)->getMorphClass() && $ownerId !== null;
    }
}
