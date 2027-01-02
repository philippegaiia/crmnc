<?php

namespace App\Filament\Concerns;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * Tabs that show what needs attention. Their counters run the same query as their list.
 *
 * @mixin ListRecords
 */
trait HasFollowUpTabs
{
    /**
     * Lists shared with the member area only have these tabs for the association's staff.
     */
    private function isStaff(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->role !== UserRole::Adherent;
    }

    private function followUpTab(string $label, Closure $scope, string $color = 'gray'): Tab
    {
        return Tab::make($label)
            ->modifyQueryUsing($scope)
            ->badge(fn (): int => $scope(static::getResource()::getEloquentQuery())->count())
            ->badgeColor($color);
    }
}
