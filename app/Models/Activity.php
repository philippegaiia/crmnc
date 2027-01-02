<?php

namespace App\Models;

use App\Enums\ActivityNature;
use App\Enums\ActivityStatus;
use App\Enums\ActivityType;
use App\Services\ParisCalendar;
use Database\Factories\ActivityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something done with a company, or a task to do. Internal to the association: members never see it.
 *
 * @property int $company_id
 * @property int|null $contact_id
 * @property int|null $product_id
 * @property ActivityNature $nature
 * @property ActivityType $type
 * @property ActivityStatus $status
 * @property Carbon|null $planned_on
 * @property Carbon|null $done_on
 * @property int|null $owner_id
 * @property string|null $campaign
 * @property string|null $comment
 * @property int $created_by
 */
#[Fillable(['company_id', 'contact_id', 'product_id', 'nature', 'type', 'status', 'planned_on', 'done_on', 'owner_id', 'campaign', 'comment', 'created_by'])]
class Activity extends Model
{
    /** @use HasFactory<ActivityFactory> */
    use HasFactory;

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ActivityStatus::open(), true);
    }

    public function isLate(): bool
    {
        return $this->isOpen() && $this->planned_on?->lessThan(ParisCalendar::today()) === true;
    }

    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', ActivityStatus::open());
    }

    /**
     * Open tasks whose due date has passed in Paris.
     *
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    public function scopeLate(Builder $query): Builder
    {
        return $query->open()->whereDate('planned_on', '<', ParisCalendar::today());
    }

    protected function casts(): array
    {
        return [
            'nature' => ActivityNature::class,
            'type' => ActivityType::class,
            'status' => ActivityStatus::class,
            'planned_on' => 'date',
            'done_on' => 'date',
        ];
    }
}
