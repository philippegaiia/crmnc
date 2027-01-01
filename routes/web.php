<?php

use App\Http\Controllers\DownloadAttestationController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::get('/attestations/{attestation}/pdf', DownloadAttestationController::class)
    ->middleware('auth')
    ->name('attestations.download');
