<?php

declare(strict_types=1);

namespace MediaUploader\Laravel;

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
            return new MediaUploaderClient(
                config('media-uploader.base_url'),
                config('media-uploader.api_key'),
                config('media-uploader.api_secret'),
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/config/media-uploader.php' => config_path('media-uploader.php'),
        ], 'media-uploader-config');
    }
}
