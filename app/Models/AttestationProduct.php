<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AttestationProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * A product exactly as it was when the attestation was issued.
 *
 * @property array{
 *     name: string,
 *     brand: string,
 *     white_label_client: string|null,
 *     category: string|null,
 *     formula_version_id?: int,
 *     formula_code: string,
 *     formula_version: int,
 *     decision: string,
 *     decided_on: string|null,
 *     derogations: list<array{id: int, ingredient: string, scope: string, reason: string, conditions: string|null, expires_at: string|null}>
 * } $snapshot
 */
#[Fillable(['attestation_id', 'product_id', 'snapshot'])]
class AttestationProduct extends Model
{
    /** @use HasFactory<AttestationProductFactory> */
    use HasFactory;

    /** @return BelongsTo<Attestation, $this> */
    public function attestation(): BelongsTo
    {
        return $this->belongsTo(Attestation::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * « Accepté », or « Accepté avec dérogation » with the first expiry date. The ingredient is not named.
     */
    public function decisionLabel(): string
    {
        $derogations = collect($this->snapshot['derogations']);

        if ($derogations->isEmpty()) {
            return 'Accepté';
        }

        $firstExpiry = $derogations->pluck('expires_at')->filter()->min();

        return 'Accepté avec dérogation'.($firstExpiry === null ? '' : " jusqu'au ".CarbonImmutable::parse($firstExpiry)->format('d/m/Y'));
    }

    protected function casts(): array
    {
        return ['snapshot' => 'array'];
    }

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw ValidationException::withMessages([
                'attestation' => 'Les produits d’une attestation émise ne peuvent pas être modifiés.',
            ]);
        };

        static::updating($refuse);
        static::deleting($refuse);
        static::creating(function (AttestationProduct $line) use ($refuse): void {
            // The PDF is stored last, so its presence means the attestation is complete.
            if ($line->attestation?->document()->exists() === true) {
                $refuse();
            }
        });
    }
}
