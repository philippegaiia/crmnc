<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\FollowUpService;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

/**
 * Counters of the staff home page. Each runs the query of the list it opens.
 */
abstract class AttentionWidget extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|array|null $columns = ['@xl' => 4, '!@lg' => 4];

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->is_active && in_array($user->role, static::roles(), true);
    }

    /**
     * @return list<UserRole>
     */
    abstract protected static function roles(): array;

    protected function followUp(): FollowUpService
    {
        return app(FollowUpService::class);
    }

    /**
     * @param  Builder<*>  $query
     */
    protected function counter(string $label, Builder $query, string $url, string $color = 'warning'): Stat
    {
        $count = $query->count();

        return Stat::make($label, $count)->url($url)->color($count === 0 ? 'gray' : $color);
    }
}
