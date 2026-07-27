<?php

declare(strict_types=1);

namespace MediaUploader\Laravel;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use MediaUploader\MediaUploaderClient;

/**
 * Optional Laravel wiring — only ever loaded when a Laravel app resolves it
 * via package auto-discovery (composer.json "extra.laravel.providers").
 * Plain-PHP consumers never touch this class.
 */
class MediaUploaderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/config/media-uploader.php', 'media-uploader');

        $this->app->singleton(MediaUploaderClient::class, function () {
            $setting = $this->currentSetting();

            return new MediaUploaderClient(
                $setting->base_url ?? config('media-uploader.base_url'),
                $setting->api_key ?? config('media-uploader.api_key'),
                $setting->api_secret ?? config('media-uploader.api_secret'),
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/config/media-uploader.php' => config_path('media-uploader.php'),
        ], 'media-uploader-config');

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
        $this->loadRoutesFrom(__DIR__ . '/routes.php');
        $this->loadViewsFrom(__DIR__ . '/resources/views', 'media-uploader');
    }

    // DB-stored settings (managed via /media-uploader/settings) take
    // priority over .env once the migration has run and a row exists —
    // guarded so apps that haven't migrated yet fall back to config() rather
    // than erroring on a missing table.
    private function currentSetting(): ?MediaUploaderSetting
    {
        if (!Schema::hasTable('media_uploader_settings')) {
            return null;
        }

        return MediaUploaderSetting::current();
    }
}
