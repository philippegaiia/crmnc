<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Filament\Resources\Companies\CompanyResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

class EditCompany extends EditRecord
{
    protected static string $resource = CompanyResource::class;

    /**
     * Everything filled in here is sent to the browser, even for hidden fields.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return Arr::except($data, CompanyResource::showsInternalDetails() ? ['commercial_status'] : ['notes_internal', 'commercial_status', 'origin']);
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
