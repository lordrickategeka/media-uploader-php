<?php

declare(strict_types=1);

namespace MediaUploader\Laravel;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use MediaUploader\MediaUploaderClient;
use RuntimeException;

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

            $baseUrl = $setting->base_url ?? config('media-uploader.base_url');
            $apiKey = $setting->api_key ?? config('media-uploader.api_key');
            $apiSecret = $setting->api_secret ?? config('media-uploader.api_secret');

            if (blank($baseUrl) || blank($apiKey) || blank($apiSecret)) {
                throw new RuntimeException(
                    'media-uploader-php is not configured yet. Either set '
                        . 'MEDIA_UPLOADER_BASE_URL/MEDIA_UPLOADER_API_KEY/MEDIA_UPLOADER_API_SECRET in .env, '
                        . 'or run `php artisan migrate` and save them at /media-uploader/settings.',
                );
            }

            return new MediaUploaderClient($baseUrl, $apiKey, $apiSecret);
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
