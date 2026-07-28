# media-uploader-php

PHP client for the partner media-upload API — issues a presigned Cloudflare R2
upload URL, PUTs your file straight to R2, then confirms it. You never handle R2
credentials directly; only the API key/secret pair issued to your partner account.

## Install

Add this repo as a VCS source in your `composer.json`, then require it:

```json
{
    "repositories": [
        { "type": "vcs", "url": "<git-url-provided-to-you>" }
    ]
}
```

```bash
composer require lordrickategeka/media-uploader-php
```

## Usage (plain PHP)

```php
use MediaUploader\MediaUploaderClient;
use MediaUploader\MediaUploaderException;

$client = new MediaUploaderClient(
    baseUrl: 'https://your-server.example.com',
    apiKey: 'your-api-key',
    apiSecret: 'your-api-secret',
);

try {
    $result = $client->uploadFile('/path/to/logo.png');
    // $result = ['ok' => true, 'mediaId' => 42, 'publicUrl' => '...', 'sizeBytes' => 12345]
    echo $result['publicUrl'];
} catch (MediaUploaderException $e) {
    // $e->errorCode() e.g. "upload_quota_exceeded", "file_too_large", "storage_quota_exceeded"
    echo $e->getMessage();
}
```

Only `image/png`, `image/jpeg`, `image/webp`, `image/gif` are accepted, up to 5MB
per file — checked client-side first for fast feedback, enforced server-side
regardless.

### Folders

Group uploads by purpose with an optional `folder` argument — it becomes part of
the R2 object key server-side:

```php
$client->uploadFile('/path/to/poster.png', folder: 'poster-images');
$client->issueUploadUrl('image/png', filesize($path), folder: 'banner-images');
```

Must be a lowercase kebab-slug (`^[a-z0-9]+(-[a-z0-9]+)*$`), max 64 characters.
Omit it and you get the default `"images"` folder, unchanged from before this
existed.

### Lower-level methods

```php
$issued = $client->issueUploadUrl('image/png', filesize($path)); // presign only
$client->confirmUpload($issued['mediaId']);                      // confirm only
$client->listMedia();                                            // this partner's uploads
$client->deleteMedia($mediaId);
$client->deleteMediaBatch([$mediaId1, $mediaId2]);
```

`uploadFile()` is the convenience wrapper most integrations should use — it
handles the presign → PUT → confirm round trip for you.

## Usage (Laravel)

The service provider auto-registers via Laravel's package discovery. Set these
in `.env`:

```
MEDIA_UPLOADER_BASE_URL=https://your-server.example.com
MEDIA_UPLOADER_API_KEY=your-api-key
MEDIA_UPLOADER_API_SECRET=your-api-secret
```

Then resolve the client from the container anywhere:

```php
use MediaUploader\MediaUploaderClient;

$client = app(MediaUploaderClient::class);
$result = $client->uploadFile($request->file('logo')->getRealPath(), $request->file('logo')->getMimeType());
```

Optionally publish the config file to customize it further:

```bash
php artisan vendor:publish --tag=media-uploader-config
```

### Settings page

A bundled `/media-uploader/settings` page lets you manage the base URL/API
key/secret through the browser instead of hand-editing `.env`. It's registered
automatically — just run the migration once after installing/updating:

```bash
php artisan migrate
```

Values saved through the page are stored in the `media_uploader_settings`
table (`api_secret` encrypted with your app's `APP_KEY`) and take priority
over `.env` from then on. Until you save anything there, `.env` keeps working
exactly as before — nothing breaks if you never touch the page.

The route is wrapped in `config('media-uploader.middleware')` (default
`['web', 'auth']`) — override it in the published config if your app needs a
specific guard or role, e.g. `['web', 'auth', 'role:admin']`.

## Error codes

`MediaUploaderException::errorCode()` returns one of:

| Code | Meaning |
|---|---|
| `missing_api_credentials` / `invalid_api_credentials` | API key/secret missing or wrong |
| `invalid_or_inactive_partner` / `partnership_expired` | Partner account not usable |
| `unsupported_content_type` | File type isn't png/jpeg/webp/gif |
| `file_too_large` | File exceeds the 5MB per-upload limit |
| `invalid_folder` | `folder` isn't a valid lowercase kebab-slug, or exceeds 64 characters |
| `upload_quota_exceeded` | Daily upload count limit hit |
| `storage_quota_exceeded` | Total storage limit hit |
| `r2_not_configured` | Server hasn't set up R2 yet (contact them) |
| `media_not_found` | No such media item for this partner |
| `object_not_found` | The PUT to R2 never actually completed |
| `mediaIds_required` / `too_many_media_ids` | Bad bulk-delete request |
| `internal_error` / `network_error` | Unexpected server or network failure |

## Testing

```bash
composer install
vendor/bin/phpunit
```

Tests run against a mocked HTTP handler — no real network or R2 access needed.
