<?php

declare(strict_types=1);

namespace MediaUploader;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use RuntimeException;

/**
 * Client for the partner media-upload API (images, presigned R2 PUT) and the
 * partner video-upload API (B2 multipart + HLS transcode). Mirrors the
 * request/response contract of /api/partner-keys/media/* and
 * /api/partner-keys/video/* on the media-uploader server — see
 * docs/partner-media-api.md and docs/partner-video-api.md in the cream-theme
 * repo for the source-of-truth contracts.
 */
class MediaUploaderClient
{
    private const ALLOWED_CONTENT_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
    private const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

    private const ALLOWED_VIDEO_CONTENT_TYPES = ['video/mp4', 'video/webm', 'video/quicktime', 'video/x-matroska'];
    private const MAX_VIDEO_UPLOAD_BYTES = 5 * 1024 * 1024 * 1024;
    private const VIDEO_EXTENSION_TO_CONTENT_TYPE = [
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'mkv' => 'video/x-matroska',
    ];
    private const DEFAULT_VIDEO_UPLOAD_CONCURRENCY = 3;
    private const DEFAULT_TRANSCODE_POLL_INTERVAL_MS = 3000;

    private ClientInterface $http;
    private string $baseUrl;
    private string $apiKey;
    private string $apiSecret;

    public function __construct(string $baseUrl, string $apiKey, string $apiSecret, ?ClientInterface $httpClient = null)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey = $apiKey;
        $this->apiSecret = $apiSecret;
        $this->http = $httpClient ?? new Client();
    }

    /**
     * @param  ?string  $folder  Groups the upload by purpose (e.g. "poster-images",
     *                           "banner-images") — becomes part of the R2 object key server-side.
     *                           Omit it and the server defaults to "images".
     */
    public function issueUploadUrl(string $contentType, int $fileSizeBytes, ?string $folder = null): array
    {
        return $this->request('POST', '/api/partner-keys/media/upload-url', [
            'json' => ['contentType' => $contentType, 'fileSizeBytes' => $fileSizeBytes, 'folder' => $folder],
        ]);
    }

    public function confirmUpload(int $mediaId): array
    {
        return $this->request('POST', "/api/partner-keys/media/{$mediaId}/confirm");
    }

    public function listMedia(): array
    {
        return $this->request('GET', '/api/partner-keys/media');
    }

    public function deleteMedia(int $mediaId): bool
    {
        $this->request('DELETE', "/api/partner-keys/media/{$mediaId}");

        return true;
    }

    public function deleteMediaBatch(array $mediaIds): array
    {
        return $this->request('DELETE', '/api/partner-keys/media', [
            'json' => ['mediaIds' => array_values($mediaIds)],
        ]);
    }

    /**
     * Convenience wrapper: validates the file client-side (server enforces
     * the same limits regardless), issues a presigned URL, PUTs the file
     * straight to R2, then confirms it.
     *
     * @param  ?string  $folder  See issueUploadUrl() — omit for the default "images" folder.
     */
    public function uploadFile(string $filePath, ?string $contentType = null, ?string $folder = null): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new InvalidArgumentException("File not found or not readable: {$filePath}");
        }

        $contentType ??= mime_content_type($filePath) ?: null;
        if ($contentType === null || !in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)) {
            throw new MediaUploaderException('unsupported_content_type', 400);
        }

        $fileSizeBytes = filesize($filePath);
        if ($fileSizeBytes === false || $fileSizeBytes <= 0 || $fileSizeBytes > self::MAX_UPLOAD_BYTES) {
            throw new MediaUploaderException('file_too_large', 400);
        }

        $issued = $this->issueUploadUrl($contentType, $fileSizeBytes, $folder);

        try {
            $this->http->request('PUT', $issued['uploadUrl'], [
                'headers' => $issued['requiredHeaders'] ?? ['Content-Type' => $contentType],
                'body' => Utils::tryFopen($filePath, 'r'),
            ]);
        } catch (GuzzleException $e) {
            throw new MediaUploaderException('object_not_found', 0, $e);
        }

        return $this->confirmUpload($issued['mediaId']);
    }

    // ---- Video (B2 multipart + HLS transcode) ----

    /**
     * @param  ?string  $folder  Same rules as issueUploadUrl()'s $folder — server default is "videos".
     * @param  ?string  $originalFilename  Optional display-only label, shown back in listVideos()/the admin panel.
     */
    public function initiateVideoUpload(
        string $contentType,
        int $fileSizeBytes,
        ?string $folder = null,
        ?string $originalFilename = null,
    ): array {
        return $this->request('POST', '/api/partner-keys/video/multipart/initiate', [
            'json' => [
                'contentType' => $contentType,
                'fileSizeBytes' => $fileSizeBytes,
                'folder' => $folder,
                'originalFilename' => $originalFilename,
            ],
        ]);
    }

    /**
     * @param  array<int, array{partNumber: int, etag: string}>  $parts  Every part's number + ETag
     *         (as collected from each part PUT's response header) — order doesn't matter, sorted server-side.
     */
    public function completeVideoUpload(int $mediaId, array $parts): array
    {
        return $this->request('POST', "/api/partner-keys/video/multipart/{$mediaId}/complete", [
            'json' => ['parts' => array_values($parts)],
        ]);
    }

    public function abortVideoUpload(int $mediaId): array
    {
        return $this->request('POST', "/api/partner-keys/video/multipart/{$mediaId}/abort");
    }

    public function listVideos(): array
    {
        return $this->request('GET', '/api/partner-keys/video');
    }

    public function deleteVideo(int $mediaId): bool
    {
        $this->request('DELETE', "/api/partner-keys/video/{$mediaId}");

        return true;
    }

    public function deleteVideoBatch(array $mediaIds): array
    {
        return $this->request('DELETE', '/api/partner-keys/video', [
            'json' => ['mediaIds' => array_values($mediaIds)],
        ]);
    }

    public function requestTranscode(int $mediaId): array
    {
        return $this->request('POST', "/api/partner-keys/video/{$mediaId}/transcode");
    }

    public function getTranscodeStatus(int $mediaId): array
    {
        return $this->request('GET', "/api/partner-keys/video/{$mediaId}/transcode");
    }

    /**
     * Convenience wrapper: validates the file client-side, initiates a
     * multipart upload, reads+PUTs each part directly to B2 (bounded
     * concurrency via Guzzle's Pool, default 3 parts at once), completes the
     * upload, and — if `transcode: true` — kicks off and polls an HLS
     * transcode job before returning. Aborts the multipart upload
     * server-side if any part fails, so B2 doesn't keep billing orphaned
     * parts.
     *
     * @param  array{
     *     contentType?: string,
     *     folder?: string,
     *     transcode?: bool,
     *     pollIntervalMs?: int,
     *     concurrency?: int,
     *     onProgress?: callable(float): void,
     * }  $options
     */
    public function uploadVideo(string $filePath, array $options = []): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new InvalidArgumentException("File not found or not readable: {$filePath}");
        }

        $contentType = $options['contentType'] ?? $this->inferVideoContentType($filePath);
        if ($contentType === null || !in_array($contentType, self::ALLOWED_VIDEO_CONTENT_TYPES, true)) {
            throw new MediaUploaderException('unsupported_content_type', 400);
        }

        $fileSizeBytes = filesize($filePath);
        if ($fileSizeBytes === false || $fileSizeBytes <= 0 || $fileSizeBytes > self::MAX_VIDEO_UPLOAD_BYTES) {
            throw new MediaUploaderException('file_too_large', 400);
        }

        $folder = $options['folder'] ?? null;
        $transcode = $options['transcode'] ?? false;
        $pollIntervalMs = $options['pollIntervalMs'] ?? self::DEFAULT_TRANSCODE_POLL_INTERVAL_MS;
        $concurrency = max(1, $options['concurrency'] ?? self::DEFAULT_VIDEO_UPLOAD_CONCURRENCY);
        $onProgress = $options['onProgress'] ?? null;

        $issued = $this->initiateVideoUpload($contentType, $fileSizeBytes, $folder, basename($filePath));
        $mediaId = $issued['mediaId'];
        $partSizeBytes = $issued['partSizeBytes'];
        $parts = $issued['parts'];
        $requiredHeaders = $issued['requiredHeaders'] ?? ['Content-Type' => $contentType];

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException("Unable to open file for reading: {$filePath}");
        }

        $results = [];
        $failures = [];
        $uploadedBytes = 0;

        try {
            $requests = function () use ($parts, $partSizeBytes, $fileSizeBytes, $handle, $requiredHeaders) {
                foreach ($parts as $part) {
                    $start = ($part['partNumber'] - 1) * $partSizeBytes;
                    $length = min($partSizeBytes, $fileSizeBytes - $start);
                    fseek($handle, $start);
                    $body = fread($handle, $length);

                    yield $part['partNumber'] => new Request('PUT', $part['uploadUrl'], $requiredHeaders, $body);
                }
            };

            $pool = new Pool($this->http, $requests(), [
                'concurrency' => $concurrency,
                'fulfilled' => function ($response, $partNumber) use (
                    &$results,
                    &$failures,
                    &$uploadedBytes,
                    $onProgress,
                    $fileSizeBytes,
                    $partSizeBytes,
                ) {
                    $etag = $response->getHeaderLine('ETag');
                    if ($etag === '') {
                        $failures[$partNumber] = "no ETag header returned — check the bucket's CORS rules expose it";

                        return;
                    }
                    $results[$partNumber] = ['partNumber' => $partNumber, 'etag' => $etag];
                    $uploadedBytes += $partSizeBytes;
                    if ($onProgress !== null) {
                        $onProgress(min(1.0, $uploadedBytes / $fileSizeBytes));
                    }
                },
                'rejected' => function ($reason, $partNumber) use (&$failures) {
                    $failures[$partNumber] = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
                },
            ]);

            $pool->promise()->wait();

            if ($failures !== []) {
                ksort($failures);
                $summary = implode('; ', array_map(
                    static fn ($partNumber) => "part {$partNumber}: {$failures[$partNumber]}",
                    array_keys($failures),
                ));
                throw new RuntimeException("Video upload failed — {$summary}");
            }
        } catch (\Throwable $e) {
            $this->abortVideoUpload($mediaId);

            throw $e;
        } finally {
            fclose($handle);
        }

        ksort($results);
        $confirmed = $this->completeVideoUpload($mediaId, array_values($results));

        if (!$transcode) {
            return $confirmed;
        }

        $this->requestTranscode($mediaId);
        while (true) {
            $status = $this->getTranscodeStatus($mediaId);
            if (in_array($status['status'], ['completed', 'failed'], true)) {
                return [...$confirmed, 'transcode' => $status];
            }
            usleep($pollIntervalMs * 1000);
        }
    }

    private function inferVideoContentType(string $filePath): ?string
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        return self::VIDEO_EXTENSION_TO_CONTENT_TYPE[$extension] ?? null;
    }

    private function request(string $method, string $path, array $options = []): array
    {
        $options['headers'] = array_merge($options['headers'] ?? [], [
            'X-Api-Key' => $this->apiKey,
            'X-Api-Secret' => $this->apiSecret,
        ]);

        try {
            $response = $this->http->request($method, $this->baseUrl . $path, $options);
        } catch (RequestException $e) {
            $this->throwFromResponse($e);
        } catch (GuzzleException $e) {
            throw new MediaUploaderException('network_error', 0, $e);
        }

        $body = (string) $response->getBody();

        return $body === '' ? [] : (json_decode($body, true) ?? []);
    }

    private function throwFromResponse(RequestException $e): never
    {
        $response = $e->getResponse();
        $status = $response?->getStatusCode() ?? 0;
        $errorCode = 'internal_error';

        if ($response !== null) {
            $decoded = json_decode((string) $response->getBody(), true);
            if (is_array($decoded) && isset($decoded['error'])) {
                $errorCode = $decoded['error'];
            }
        }

        throw new MediaUploaderException($errorCode, $status, $e);
    }
}
