<?php

namespace App\Filament\Portal\Widgets;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Services\MemberDashboardService;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * Member home page: always about the company of the person signed in.
 */
class MemberOverview extends Widget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.portal.widgets.member-overview';

    public static function canView(): bool
    {
        return self::company() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $company = self::company();
        abort_if($company === null, 403);

        return app(MemberDashboardService::class)->for($company);
    }

    private static function company(): ?Company
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->is_active && $user->role === UserRole::Adherent ? $user->company : null;
    }
}
