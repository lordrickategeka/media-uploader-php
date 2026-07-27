<?php

return [
    'base_url' => env('MEDIA_UPLOADER_BASE_URL'),
    'api_key' => env('MEDIA_UPLOADER_API_KEY'),
    'api_secret' => env('MEDIA_UPLOADER_API_SECRET'),

    // Applied to the bundled /media-uploader/settings routes. The SDK
    // doesn't assume a specific guard or role system — override this if
    // your app needs e.g. ['web', 'auth', 'role:admin'].
    'middleware' => ['web', 'auth'],
];
