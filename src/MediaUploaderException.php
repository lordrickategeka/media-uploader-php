<?php

declare(strict_types=1);

namespace MediaUploader;

use RuntimeException;
use Throwable;

class MediaUploaderException extends RuntimeException
{
    private const FRIENDLY_MESSAGES = [
        'missing_api_credentials' => 'API key/secret headers were not sent.',
        'invalid_api_credentials' => 'The API key/secret pair is invalid.',
        'invalid_or_inactive_partner' => 'This partner does not exist or has been deactivated.',
        'partnership_expired' => 'This partner\'s access has expired.',
        'unsupported_content_type' => 'That file type is not supported (png, jpeg, webp, gif only).',
        'file_too_large' => 'File is too large (5MB max per upload).',
        'invalid_folder' => 'That folder name is not valid (lowercase letters, numbers and hyphens only).',
        'mediaIds_required' => 'No media IDs were provided for the bulk delete.',
        'too_many_media_ids' => 'Too many media IDs in a single bulk delete request.',
        'upload_quota_exceeded' => 'This partner has hit their daily upload limit.',
        'storage_quota_exceeded' => 'This partner has hit their total storage limit.',
        'r2_not_configured' => 'R2 is not configured on the server yet.',
        'media_not_found' => 'That media item does not exist for this partner.',
        'object_not_found' => 'The file never actually landed in R2 — the PUT to the upload URL may have failed.',
        'internal_error' => 'The server hit an internal error.',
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
