<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Filament\Resources\Activities\ActivityResource;
use App\Filament\Resources\Memberships\MembershipResource;
use App\Models\Activity;
use App\Models\Membership;

class ManagerAttention extends AttentionWidget
{
    protected static ?int $sort = 1;

    protected ?string $heading = 'À traiter';

    protected static function roles(): array
    {
        return [UserRole::Admin, UserRole::Gestionnaire];
    }

    protected function getStats(): array
    {
        $followUp = $this->followUp();
        $memberships = fn (string $tab): string => MembershipResource::getUrl('index', ['tab' => $tab]);

        return [
            $this->counter('Tâches en retard', $followUp->lateTasks(Activity::query()), ActivityResource::getUrl('index', ['tab' => 'late'])),
            $this->counter('Adhésions à renouveler', $followUp->renewals(Membership::query()), $memberships('renewals')),
            $this->counter('Soldes à régler', $followUp->unpaidMemberships(Membership::query()), $memberships('unpaid')),
            $this->counter('Attestations à préparer', $followUp->attestationsToPrepare(Membership::query()), $memberships('to_attest')),
        ];
    }
}
