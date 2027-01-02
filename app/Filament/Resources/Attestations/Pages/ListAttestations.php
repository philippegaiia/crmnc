<?php

namespace App\Filament\Resources\Attestations\Pages;

use App\Filament\Resources\Attestations\AttestationResource;
use Filament\Resources\Pages\ListRecords;

class ListAttestations extends ListRecords
{
    protected static string $resource = AttestationResource::class;
}
