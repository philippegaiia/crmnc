<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum DerogationScope: string implements HasColor, HasLabel
{
    case AllUses = 'tous_usages';
    case Version = 'version';
    case Line = 'ligne';
    case Product = 'produit';

    public function getLabel(): string
    {
        return match ($this) {
            self::AllUses => 'Tous les usages du laboratoire',
            self::Version => 'Version de formule',
            self::Line => 'Ligne de formule',
            self::Product => 'Produit',
        };
    }

    public function getColor(): string
    {
        return $this === self::AllUses ? 'warning' : 'gray';
    }

    /**
     * Foreign key this scope requires, or null when it covers every use.
     */
    public function targetColumn(): ?string
    {
        return match ($this) {
            self::AllUses => null,
            self::Version => 'formula_version_id',
            self::Line => 'formula_line_id',
            self::Product => 'product_id',
        };
    }
}
