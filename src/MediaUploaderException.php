<?php

declare(strict_types=1);

namespace MediaUploader;

use RuntimeException;
use Throwable;

class MediaUploaderException extends RuntimeException
{
    // Covers both the image media API (docs/partner-media-api.md) and the
    // video API (docs/partner-video-api.md) in the cream-theme repo — a
    // partner integration using this client may hit either. Mirrors
    // media-uploader-node's src/errors.js FRIENDLY_MESSAGES; keep the two in
    // sync if the server's error vocabulary changes (see cream-theme-api-hub.md).
    private const FRIENDLY_MESSAGES = [
        'missing_api_credentials' => 'API key/secret headers were not sent.',
        'invalid_api_credentials' => 'The API key/secret pair is invalid.',
        'invalid_or_inactive_partner' => 'This partner does not exist or has been deactivated.',
        'partnership_expired' => 'This partner\'s access has expired.',

        // Shared by both APIs — the exact type/size limit depends on which
        // endpoint returned it (5MB images vs 5GB video), so the message
        // stays generic rather than naming one or the other.
        'unsupported_content_type' => 'That file type is not supported for this upload type.',
        'file_too_large' => 'File is too large for this upload type.',
        'invalid_folder' => 'That folder name is not valid (lowercase letters, numbers and hyphens only).',
        'mediaIds_required' => 'No media IDs were provided for the bulk delete.',
        'too_many_media_ids' => 'Too many media IDs in a single bulk delete request.',
        'upload_quota_exceeded' => 'This partner has hit their daily upload limit.',
        'storage_quota_exceeded' => 'This partner has hit their total storage limit.',
        'r2_not_configured' => 'R2 is not configured on the server yet.',
        'media_not_found' => 'That media item does not exist for this partner.',
        'object_not_found' => 'The file never actually landed in storage — the PUT to the upload URL may have failed.',

        // Video API additions
        'b2_not_configured' => 'B2 is not configured on the server yet.',
        'parts_required' => 'No parts were provided to complete the multipart upload.',
        'upload_not_pending' => 'That upload has already been confirmed or aborted.',
        'video_not_confirmed' => 'The video must be a confirmed upload before it can be transcoded.',

        'internal_error' => 'The server hit an internal error.',
        'network_error' => 'A network error occurred while talking to the server.',
    ];

    private string $errorCode;

    private int $httpStatus;

    public function __construct(string $errorCode, int $httpStatus, ?Throwable $previous = null)
    {
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;

        parent::__construct(
            self::FRIENDLY_MESSAGES[$errorCode] ?? "Request failed: {$errorCode}",
            0,
            $previous,
        );
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}
