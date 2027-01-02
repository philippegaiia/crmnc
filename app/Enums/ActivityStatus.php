<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ActivityStatus: string implements HasColor, HasLabel
{
    case ToDo = 'a_faire';
    case InProgress = 'en_cours';
    case Done = 'terminee';
    case Cancelled = 'annulee';

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::ToDo, self::InProgress];
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::ToDo => 'À faire',
            self::InProgress => 'En cours',
            self::Done => 'Terminée',
            self::Cancelled => 'Annulée',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::ToDo => 'warning',
            self::InProgress => 'info',
            self::Done => 'success',
            self::Cancelled => 'gray',
        };
    }
}
