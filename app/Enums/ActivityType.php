<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ActivityType: string implements HasLabel
{
    case Call = 'appel';
    case Email = 'email';
    case StandardFileSent = 'dossier_type_envoye';
    case FollowUp = 'relance';
    case MarketingKitSent = 'kit_marketing_envoye';
    case BacklinkChecked = 'lien_retour_verifie';
    case WebsiteChecked = 'site_verifie';
    case DerogationPageCreated = 'page_derogations_creee';
    case BookletParticipation = 'participation_livret';
    case Meeting = 'reunion';
    case Note = 'note';
    case Other = 'autre';

    public function getLabel(): string
    {
        return match ($this) {
            self::Call => 'Appel',
            self::Email => 'E-mail',
            self::StandardFileSent => 'Dossier type envoyé',
            self::FollowUp => 'Relance',
            self::MarketingKitSent => 'Kit marketing envoyé',
            self::BacklinkChecked => 'Lien retour vérifié',
            self::WebsiteChecked => 'Site vérifié',
            self::DerogationPageCreated => 'Page dérogations créée',
            self::BookletParticipation => 'Participation au livret',
            self::Meeting => 'Réunion',
            self::Note => 'Note',
            self::Other => 'Autre',
        };
    }
}
