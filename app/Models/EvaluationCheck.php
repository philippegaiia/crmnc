<?php

namespace App\Models;

use App\Enums\EvaluationCheckResult;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * One criterion of the checklist, copied from the settings when the evaluation opens.
 *
 * @property string $criterion
 * @property bool $is_required
 * @property EvaluationCheckResult|null $result
 * @property string|null $comment
 */
#[Fillable([
    'formula_evaluation_id',
    'criterion',
    'is_required',
    'position',
    'result',
    'comment',
    'evidence_document_id',
    'evaluator_id',
    'checked_at',
])]
class EvaluationCheck extends Model
{
    /** @return BelongsTo<FormulaEvaluation, $this> */
    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(FormulaEvaluation::class, 'formula_evaluation_id');
    }

    /** @return BelongsTo<User, $this> */
    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluator_id');
    }

    /** @return BelongsTo<Document, $this> */
    public function evidenceDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'evidence_document_id');
    }

    public function answerHash(): string
    {
        return self::hashAnswer($this->result, $this->comment);
    }

    public static function hashAnswer(?EvaluationCheckResult $result, ?string $comment): string
    {
        return hash('sha256', $result?->value.'|'.$comment);
    }

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'result' => EvaluationCheckResult::class,
            'checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (EvaluationCheck $check): void {
            if (FormulaEvaluation::isDecidedId($check->formula_evaluation_id)
                || FormulaEvaluation::isDecidedId($check->getRawOriginal('formula_evaluation_id'))) {
                throw FormulaEvaluation::decidedException();
            }
        });

        static::deleting(function (): void {
            throw ValidationException::withMessages([
                'evaluation' => "Un contrôle d'évaluation ne peut pas être supprimé.",
            ]);
        });
    }
}
