<?php

use App\Http\Controllers\DownloadAttestationController;
use App\Livewire\PublicRegister;
use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::get('/', fn (SettingsService $settings): RedirectResponse => to_route(
    $settings->isPublicRegisterOpen() ? 'public-register' : 'filament.portal.auth.login',
))->name('home');

Route::livewire('/registre', PublicRegister::class)
    ->middleware('throttle:public-register')
    ->name('public-register');

Route::get('/attestations/{attestation}/pdf', DownloadAttestationController::class)
    ->middleware('auth')
    ->name('attestations.download');
