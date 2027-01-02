<?php

namespace App\Models;

use App\Enums\CompanyCommercialStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * One change of a company's commercial status, written only by CompanyStatusService and when a company is created.
 *
 * @property int $company_id
 * @property CompanyCommercialStatus|null $from_status
 * @property CompanyCommercialStatus $to_status
 * @property string|null $reason
 * @property int|null $changed_by
 * @property Carbon $created_at
 */
#[Fillable(['company_id', 'from_status', 'to_status', 'reason', 'changed_by'])]
class CommercialStatusHistory extends Model
{
    public const UPDATED_AT = null;

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    protected function casts(): array
    {
        return [
            'from_status' => CompanyCommercialStatus::class,
            'to_status' => CompanyCommercialStatus::class,
        ];
    }

    protected static function booted(): void
    {
        $refuse = function (): void {
            throw ValidationException::withMessages(['history' => "L'historique des statuts ne peut pas être modifié."]);
        };

        static::updating($refuse);
        static::deleting($refuse);
    }
}
