<?php

namespace App\Models;

use App\Enums\AttestationStatus;
use Database\Factories\AttestationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Official document listing a company's accepted products. What it says is frozen in the snapshots and the stored PDF;
 * only AttestationIssuanceService can change its status.
 *
 * @property AttestationStatus $status
 * @property Carbon $issued_at
 * @property Carbon $valid_from
 * @property Carbon $valid_until
 * @property Carbon|null $revoked_at
 * @property array{company: array{legal_name: string, address: list<string>}, association: array{name: string, address: string|null, signatory_name: string|null, signatory_role: string|null, wording: string}} $snapshot
 */
#[Fillable([
    'company_id',
    'membership_id',
    'number',
    'year',
    'sequence',
    'status',
    'issued_at',
    'issued_by',
    'valid_from',
    'valid_until',
    'template_version',
    'snapshot',
    'replaces_id',
    'replacement_reason',
    'revoked_at',
    'revoked_by',
    'revocation_reason',
])]
class Attestation extends Model
{
    /** @use HasFactory<AttestationFactory> */
    use HasFactory;

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** @return HasMany<AttestationProduct, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(AttestationProduct::class);
    }

    /**
     * Whether it lists this product with its current formula version.
     */
    public function lists(Product $product): bool
    {
        $version = $product->currentFormulaVersion;

        return $version !== null && $this->products->contains(
            fn (AttestationProduct $line): bool => $line->product_id === $product->getKey()
                && (isset($line->snapshot['formula_version_id'])
                    ? $line->snapshot['formula_version_id'] === $version->getKey()
                    : $line->snapshot['formula_code'] === $version->formula?->internal_code && $line->snapshot['formula_version'] === $version->version_number),
        );
    }

    /** @return MorphOne<Document, $this> */
    public function document(): MorphOne
    {
        return $this->morphOne(Document::class, 'documentable');
    }

    /** @return BelongsTo<User, $this> */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** @return BelongsTo<User, $this> */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    /** @return BelongsTo<Attestation, $this> */
    public function replaced(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    /** @return HasOne<Attestation, $this> */
    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_id');
    }

    protected function casts(): array
    {
        return [
            'status' => AttestationStatus::class,
            'issued_at' => 'datetime',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'snapshot' => 'array',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw ValidationException::withMessages([
                'attestation' => 'Une attestation émise ne peut pas être modifiée ; remplacez-la ou révoquez-la.',
            ]);
        });

        static::deleting(function (): void {
            throw ValidationException::withMessages([
                'attestation' => 'Une attestation ne peut pas être supprimée.',
            ]);
        });
    }
}
