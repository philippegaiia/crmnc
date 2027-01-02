<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Derived validation status of a laboratory ingredient (BUILD_SPEC §12 "Ingredient derived status").
 */
enum LabIngredientStatus: string implements HasColor, HasLabel
{
    case NotSubmitted = 'brouillon';
    case Submitted = 'soumis';
    case UnderReview = 'en_revue';
    case InformationRequested = 'info_demandee';
    case Approved = 'approuve';
    case Refused = 'refuse';
    case Expired = 'expire';

    public function getLabel(): string
    {
        return match ($this) {
            self::NotSubmitted => 'Brouillon',
            self::Submitted => 'Soumis',
            self::UnderReview => 'En revue',
            self::InformationRequested => 'Informations demandées',
            self::Approved => 'Approuvé',
            self::Refused => 'Refusé',
            self::Expired => 'Expiré',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::NotSubmitted => 'gray',
            self::Submitted => 'info',
            self::UnderReview, self::InformationRequested => 'warning',
            self::Approved => 'success',
            self::Refused, self::Expired => 'danger',
        };
    }

    /**
     * Whether the member may submit the ingredient for a new review from this status.
     */
    public function canBeSubmitted(): bool
    {
        return in_array($this, [self::NotSubmitted, self::InformationRequested, self::Refused, self::Expired], true);
    }
}
