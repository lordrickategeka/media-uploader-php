<?php

use Illuminate\Support\Facades\Route;
use MediaUploader\Laravel\Http\Controllers\MediaUploaderSettingsController;

// Middleware is left to the consuming app to configure (config('media-uploader.middleware'),
// default ['web', 'auth']) — the SDK doesn't assume a specific guard or role
// system (e.g. spatie/laravel-permission), just that *some* auth applies.
Route::middleware(config('media-uploader.middleware', ['web', 'auth']))
    ->prefix('media-uploader')
    ->name('media-uploader.')
    ->group(function () {
        Route::get('/settings', [MediaUploaderSettingsController::class, 'edit'])->name('settings.edit');
        Route::post('/settings', [MediaUploaderSettingsController::class, 'update'])->name('settings.update');
        Route::post('/settings/test', [MediaUploaderSettingsController::class, 'test'])->name('settings.test');
    });
