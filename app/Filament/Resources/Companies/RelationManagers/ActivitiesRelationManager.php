<?php

namespace App\Filament\Resources\Companies\RelationManagers;

use App\Filament\Concerns\ManagesActivities;
use App\Filament\Resources\Activities\Tables\ActivitiesTable;
use App\Models\Company;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Hidden from members by ActivityPolicy::viewAny().
 */
class ActivitiesRelationManager extends RelationManager
{
    use ManagesActivities;

    public const string ACTIVITIES_CHANGED = 'company-activities-changed';

    protected static string $relationship = 'activities';

    protected static ?string $title = 'Suivi';

    public function isReadOnly(): bool
    {
        return false;
    }

    private function afterActivityChange(): void
    {
        $this->dispatch(self::ACTIVITIES_CHANGED);
    }

    public function table(Table $table): Table
    {
        $company = $this->getOwnerRecord();
        abort_unless($company instanceof Company, 404);

        $table = ActivitiesTable::configure($table)
            ->modelLabel('activité')
            ->pluralModelLabel('activités')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['company', 'contact', 'product', 'owner']))
            ->headerActions($this->activityCreationActions($company, fn (): Company => $company))
            ->recordActions($this->activityRecordActions());

        $table->getColumn('company.legal_name')?->hidden();

        return $table;
    }
}
