<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Activities\ActivityResource;
use App\Filament\Resources\Companies\CompanyResource;
use App\Models\Activity;
use App\Models\User;
use App\Services\FollowUpService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class MyNextTasks extends TableWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 3;

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->is_active && $user->role->isAssociationManager();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Mes prochaines tâches')
            ->query(function (): Builder {
                $user = Filament::auth()->user();
                abort_unless($user instanceof User, 403);

                return app(FollowUpService::class)->tasksOf(Activity::query()->with('company'), $user)
                    ->orderBy('planned_on')
                    ->orderBy('id')
                    ->limit(5);
            })
            ->paginated(false)
            ->emptyStateHeading('Aucune tâche')
            ->emptyStateDescription('Les tâches dont vous êtes responsable apparaîtront ici.')
            ->headerActions([
                Action::make('all')->label('Toutes mes tâches')->link()->url(ActivityResource::getUrl('index', ['tab' => 'mine'])),
            ])
            ->recordUrl(fn (Activity $record): string => CompanyResource::getUrl('view', ['record' => $record->company_id]))
            ->columns([
                TextColumn::make('planned_on')
                    ->label('Échéance')
                    ->date('d/m/Y')
                    ->color(fn (Activity $record): ?string => $record->isLate() ? 'danger' : null)
                    ->description(fn (Activity $record): ?string => $record->isLate() ? 'En retard' : null),
                TextColumn::make('type')->label('Type'),
                TextColumn::make('company.legal_name')->label('Société')->wrap(),
            ]);
    }
}
