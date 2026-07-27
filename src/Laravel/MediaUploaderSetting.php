<?php

declare(strict_types=1);

namespace MediaUploader\Laravel;

use Illuminate\Database\Eloquent\Model;

/**
 * Singleton row (id always 1) — the settings page (MediaUploaderSettingsController)
 * is the only writer. api_secret uses Laravel's built-in `encrypted` cast, so
 * it's stored encrypted with the consuming app's own APP_KEY.
 */
class MediaUploaderSetting extends Model
{
    protected $table = 'media_uploader_settings';

    protected $fillable = ['base_url', 'api_key', 'api_secret'];

    protected $casts = [
        'api_secret' => 'encrypted',
    ];

    public static function current(): ?self
    {
        return static::query()->find(1);
    }
}
