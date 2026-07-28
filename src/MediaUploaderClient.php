<?php

declare(strict_types=1);

namespace MediaUploader;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;

/**
 * Client for the partner media-upload API: issues a presigned R2 upload URL,
 * PUTs a file straight to R2, then confirms it. Mirrors the request/response
 * contract of /api/partner-keys/media/* on the media-uploader server.
 */
class MediaUploaderClient
{
    private const ALLOWED_CONTENT_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
    private const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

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
