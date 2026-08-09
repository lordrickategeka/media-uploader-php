# media-uploader-php

PHP client for the partner media-upload and video-upload API — issues presigned
upload URLs, PUTs your file straight to storage (Cloudflare R2 for images,
Backblaze B2 for video), then confirms it. You never handle R2/B2 credentials
directly; only the API key/secret pair issued to your partner account. Sibling of
`media-uploader-node` — same contract, same error-code vocabulary, for
non-Laravel/Node consumers.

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

## Usage — video

Video files are much larger than images, so this uses real S3-style multipart
upload (the file is split into parts, each PUT directly to B2 — concurrently, via
Guzzle's `Pool`) instead of one PUT — and optionally, a transcode step that
normalizes whatever you uploaded into HLS, playable through the main site's
existing player.

```php
$result = $client->uploadVideo('/path/to/episode.mp4', [
    'folder' => 'vod',
    'transcode' => true, // wait for HLS transcoding to finish before returning
    'onProgress' => fn (float $fraction) => printf("%d%% uploaded\n", (int) round($fraction * 100)),
]);

echo $result['publicUrl'];             // the raw uploaded file's URL
echo $result['transcode']['outputUrl']; // the HLS master.m3u8 URL, once transcode.status === 'completed'
```

Only `video/mp4`, `video/webm`, `video/quicktime`, `video/x-matroska` are accepted,
up to 5GB per file. `uploadVideo()`:

1. Initiates the multipart upload.
2. Reads and PUTs each part directly to B2 (3 at a time by default — tune with
   `concurrency`), bypassing your server entirely.
3. Completes the upload once every part has landed.
4. If `transcode: true`, requests a transcode and polls (`pollIntervalMs`, default
   3000ms) until it's `completed` or `failed`, then returns the confirmed upload
   with a `transcode` key holding the final status.

If any part fails partway through, the multipart upload is aborted server-side
automatically (so B2 doesn't keep billing orphaned parts) and an exception is
thrown summarizing which part(s) failed.

### Folders

Same rules as the image API's `folder` — omit it for the default `"videos"`
folder:

```php
$client->uploadVideo('/path/to/episode.mp4', ['folder' => 'vod']);
```

### Lower-level methods

```php
$issued = $client->initiateVideoUpload('video/mp4', filesize($path)); // presign every part
$client->completeVideoUpload($issued['mediaId'], $parts);             // $parts: [['partNumber' => .., 'etag' => ..], ...]
$client->abortVideoUpload($issued['mediaId']);
$client->listVideos();
$client->deleteVideo($mediaId);
$client->deleteVideoBatch([$mediaId1, $mediaId2]);

$client->requestTranscode($mediaId);   // -> ['jobId' => .., 'status' => 'queued']
$client->getTranscodeStatus($mediaId); // -> ['status' => .., 'outputUrl' => .., 'errorMessage' => .., ...]
```

`uploadVideo()` is the convenience wrapper most integrations should use — reach
for these only if you need control over individual parts (e.g. streaming from
somewhere other than local disk) or want to trigger/poll a transcode separately
from the upload.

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
| `unsupported_content_type` | File type isn't valid for this upload type (image or video) |
| `file_too_large` | File exceeds the per-upload limit for this upload type (5MB image / 5GB video) |
| `invalid_folder` | `folder` isn't a valid lowercase kebab-slug, or exceeds 64 characters |
| `upload_quota_exceeded` | Daily upload count limit hit |
| `storage_quota_exceeded` | Total storage limit hit |
| `r2_not_configured` | Server hasn't set up R2 yet (contact them) — images only |
| `b2_not_configured` | Server hasn't set up B2 yet (contact them) — video only |
| `media_not_found` | No such media/video item for this partner |
| `object_not_found` | The PUT to storage never actually completed |
| `parts_required` | Video `complete` called with no parts |
| `upload_not_pending` | Video `complete`/`abort` called on a row already confirmed or aborted |
| `video_not_confirmed` | Transcode requested on a video that isn't a confirmed upload yet |
| `mediaIds_required` / `too_many_media_ids` | Bad bulk-delete request |
| `internal_error` / `network_error` | Unexpected server or network failure |

This is a public contract shared with `media-uploader-node` — a new code is
safe/additive, a renamed/removed one is breaking and must be propagated to both
SDKs (see `cream-theme-api-hub.md` in the workspace root).

## Testing

```bash
composer install
vendor/bin/phpunit
```

Tests run against a mocked HTTP handler — no real network or R2/B2 access needed.
