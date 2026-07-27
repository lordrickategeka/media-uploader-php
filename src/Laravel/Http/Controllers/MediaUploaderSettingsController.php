<?php

declare(strict_types=1);

namespace MediaUploader\Laravel\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MediaUploader\Laravel\MediaUploaderSetting;
use MediaUploader\MediaUploaderClient;
use MediaUploader\MediaUploaderException;

/**
 * Lets an admin manage the base URL / API key / API secret this app uses to
 * talk to the media-upload server, without hand-editing .env. Values are
 * persisted via MediaUploaderSetting; MediaUploaderServiceProvider::register()
 * prefers that row over config('media-uploader.*') once one exists.
 */
class MediaUploaderSettingsController
{
    public function edit(): View
    {
        $setting = MediaUploaderSetting::current();

        return view('media-uploader::settings', [
            'baseUrl' => $setting->base_url ?? config('media-uploader.base_url'),
            'apiKey' => $setting->api_key ?? config('media-uploader.api_key'),
            'apiSecretSet' => filled($setting->api_secret ?? config('media-uploader.api_secret')),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $this->validated($request);
        $apiSecret = $this->resolveSecret($validated);

        if (blank($apiSecret)) {
            return back()->withErrors(['api_secret' => 'An API secret is required for initial setup.'])->withInput();
        }

        $setting = MediaUploaderSetting::current();
        if (!$setting) {
            $setting = new MediaUploaderSetting();
            $setting->id = 1;
        }
        $setting->base_url = $validated['base_url'];
        $setting->api_key = $validated['api_key'];
        $setting->api_secret = $apiSecret;
        $setting->save();

        return redirect()->route('media-uploader.settings.edit')->with('status', 'Settings saved.');
    }

    // Issues a real listMedia() call with the (possibly not-yet-saved)
    // values, mirroring the "Test connection" button on the main server's
    // own R2 settings page — lets an admin verify before committing to Save.
    public function test(Request $request): RedirectResponse
    {
        $validated = $this->validated($request);
        $apiSecret = $this->resolveSecret($validated);

        if (blank($apiSecret)) {
            return back()->withErrors(['api_secret' => 'Enter an API secret first.'])->withInput();
        }

        try {
            (new MediaUploaderClient($validated['base_url'], $validated['api_key'], $apiSecret))->listMedia();
        } catch (MediaUploaderException $e) {
            return back()->withErrors(['connection' => "Connection failed: {$e->getMessage()}"])->withInput();
        }

        return back()->with('status', 'Connection succeeded.')->withInput();
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'base_url' => ['required', 'url'],
            'api_key' => ['required', 'string'],
            'api_secret' => ['nullable', 'string'],
        ]);
    }

    // Blank api_secret input means "keep the current one" — same convention
    // as cream-theme/admin/src/pages/R2Config.jsx's own secret field.
    private function resolveSecret(array $validated): ?string
    {
        if (filled($validated['api_secret'] ?? null)) {
            return $validated['api_secret'];
        }

        $setting = MediaUploaderSetting::current();

        return $setting->api_secret ?? config('media-uploader.api_secret');
    }
}
