<?php

namespace App\Filament\Resources\Activities\Pages;

use App\Filament\Concerns\ManagesActivities;
use App\Filament\Resources\Activities\ActivityResource;
use App\Models\Activity;
use App\Models\Company;
use App\Models\User;
use App\Services\FollowUpService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ListActivities extends ListRecords
{
    use ManagesActivities;

    protected static string $resource = ActivityResource::class;

    public function table(Table $table): Table
    {
        return parent::table($table)->recordActions($this->activityRecordActions());
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $followUp = app(FollowUpService::class);
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);
        $mine = fn (Builder $query): Builder => $followUp->tasksOf($query, $user);

        return [
            ...($user->role->isAssociationManager() ? [
                'mine' => Tab::make('Mes tâches')->modifyQueryUsing($mine)->badge(fn (): int => $mine(Activity::query())->count()),
            ] : []),
            'late' => Tab::make('En retard')
                ->modifyQueryUsing($followUp->lateTasks(...))
                ->badge(fn (): int => $followUp->lateTasks(Activity::query())->count())
                ->badgeColor('danger'),
            'open' => Tab::make('Toutes les tâches')
                ->modifyQueryUsing($followUp->openTasks(...))
                ->badge(fn (): int => $followUp->openTasks(Activity::query())->count()),
            'done' => Tab::make('Activités réalisées')->modifyQueryUsing($followUp->doneActivities(...)),
        ];
    }

    private function afterActivityChange(): void {}

    protected function getHeaderActions(): array
    {
        return $this->activityCreationActions(
            null,
            fn (array $data): Company => Company::query()->whereKey($data['company_id'])->firstOrFail(),
        );
    }
}
