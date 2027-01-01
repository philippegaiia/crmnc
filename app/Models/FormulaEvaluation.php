<?php

namespace App\Models;

use App\Enums\EvaluationDecision;
use App\Enums\EvaluationStatus;
use Database\Factories\FormulaEvaluationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * @property EvaluationStatus $workflow_status
 * @property EvaluationDecision|null $decision
 * @property Carbon $received_at
 * @property Carbon|null $complete_at
 * @property Carbon|null $due_at
 * @property Carbon|null $paused_at
 * @property Carbon|null $decided_at
 * @property int|null $sla_days
 * @property int $total_paused_seconds
 * @property FormulaVersion $formulaVersion
 */
#[Fillable([
    'formula_version_id',
    'grid_version',
    'workflow_status',
    'received_at',
    'complete_at',
    'sla_days',
    'due_at',
    'paused_at',
    'total_paused_seconds',
    'evaluator_id',
    'status_comment',
    'decision',
    'decided_at',
    'decided_by',
    'summary',
])]
class FormulaEvaluation extends Model
{
    /** @use HasFactory<FormulaEvaluationFactory> */
    use HasFactory;

    protected $attributes = [
        'workflow_status' => EvaluationStatus::ToCheck->value,
        'total_paused_seconds' => 0,
    ];

    /** @return BelongsTo<FormulaVersion, $this> */
    public function formulaVersion(): BelongsTo
    {
        return $this->belongsTo(FormulaVersion::class);
    }

    /** @return HasMany<EvaluationCheck, $this> */
    public function checks(): HasMany
    {
        return $this->hasMany(EvaluationCheck::class)->orderBy('position');
    }

    /** @return BelongsTo<User, $this> */
    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluator_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    protected function casts(): array
    {
        return [
            'workflow_status' => EvaluationStatus::class,
            'decision' => EvaluationDecision::class,
            'received_at' => 'datetime',
            'complete_at' => 'datetime',
            'due_at' => 'datetime',
            'paused_at' => 'datetime',
            'decided_at' => 'datetime',
            'sla_days' => 'integer',
            'total_paused_seconds' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (FormulaEvaluation $evaluation): void {
            if (self::isDecidedId($evaluation->getKey())) {
                throw self::decidedException();
            }
        });

        static::deleting(function (): void {
            throw ValidationException::withMessages([
                'evaluation' => 'Une évaluation ne peut pas être supprimée.',
            ]);
        });
    }

    public static function isDecidedId(mixed $evaluationId): bool
    {
        return self::query()->whereKey($evaluationId)->where('workflow_status', EvaluationStatus::Decided)->exists();
    }

    public static function decidedException(): ValidationException
    {
        return ValidationException::withMessages([
            'evaluation' => 'Une évaluation décidée ne peut plus être modifiée.',
        ]);
    }
}
