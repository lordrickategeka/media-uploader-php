<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Single-row table (id is always 1) holding the media-uploader base URL /
// API key / API secret for the consuming app — lets the settings page
// persist edits in the DB instead of requiring a hand-edited .env. See
// MediaUploaderSetting and MediaUploaderServiceProvider::register(), which
// falls back to config('media-uploader.*') (.env) when no row exists yet.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_uploader_settings', function (Blueprint $table) {
            $table->id();
            $table->string('base_url');
            $table->string('api_key');
            $table->text('api_secret');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_uploader_settings');
    }
};
