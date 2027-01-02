<?php

namespace App\Filament\Widgets;

use App\Enums\CompanyCommercialStatus;
use App\Enums\UserRole;
use App\Filament\Resources\Companies\CompanyResource;
use App\Models\Company;
use App\Services\FollowUpService;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ProspectsOverview extends AttentionWidget
{
    protected static ?int $sort = 5;

    protected ?string $heading = 'Prospects';

    protected static function roles(): array
    {
        return [UserRole::Admin, UserRole::Gestionnaire];
    }

    protected function getStats(): array
    {
        return array_map(fn (CompanyCommercialStatus $status): Stat => $this->counter(
            $status->getLabel(),
            Company::query()->where('commercial_status', $status),
            CompanyResource::getUrl('index', ['tab' => 'prospects', 'filters' => ['commercial_status' => ['value' => $status->value]]]),
        ), FollowUpService::prospectStatuses());
    }
}
