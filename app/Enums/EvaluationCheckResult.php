<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EvaluationCheckResult: string implements HasColor, HasLabel
{
    case Compliant = 'conforme';
    case NonCompliant = 'non_conforme';
    case NotApplicable = 'non_applicable';
    case MissingInformation = 'info_manquante';

    public function getLabel(): string
    {
        return match ($this) {
            self::Compliant => 'Conforme',
            self::NonCompliant => 'Non conforme',
            self::NotApplicable => 'Non applicable',
            self::MissingInformation => 'Information manquante',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Compliant => 'success',
            self::NonCompliant => 'danger',
            self::NotApplicable => 'gray',
            self::MissingInformation => 'warning',
        };
    }

    /**
     * Whether this answer lets a required check pass (BUILD_SPEC §6 rule 6).
     */
    public function allowsAcceptance(): bool
    {
        return in_array($this, [self::Compliant, self::NotApplicable], true);
    }
}
