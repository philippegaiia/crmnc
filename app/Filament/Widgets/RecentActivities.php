<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Activities\ActivityResource;
use App\Filament\Resources\Companies\CompanyResource;
use App\Models\Activity;
use App\Services\FollowUpService;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class RecentActivities extends TableWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 4;

    public static function canView(): bool
    {
        return ActivityResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Dernières activités')
            ->query(fn (): Builder => app(FollowUpService::class)->doneActivities(Activity::query()->with('company'))
                ->orderByDesc('done_on')
                ->orderByDesc('id')
                ->limit(5))
            ->paginated(false)
            ->emptyStateHeading('Aucune activité')
            ->headerActions([
                Action::make('all')->label('Toutes les activités')->link()->url(ActivityResource::getUrl('index', ['tab' => 'done'])),
            ])
            ->recordUrl(fn (Activity $record): string => CompanyResource::getUrl('view', ['record' => $record->company_id]))
            ->columns([
                TextColumn::make('done_on')->label('Date')->date('d/m/Y'),
                TextColumn::make('type')->label('Type'),
                TextColumn::make('company.legal_name')->label('Société')->wrap(),
            ]);
    }
}
