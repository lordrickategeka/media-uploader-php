<?php

declare(strict_types=1);

namespace MediaUploader\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MediaUploader\MediaUploaderClient;
use MediaUploader\MediaUploaderException;
use PHPUnit\Framework\TestCase;

class MediaUploaderClientTest extends TestCase
{
    private string $tmpFile;

    protected function setUp(): void
    {
        $this->tmpFile = tempnam(sys_get_temp_dir(), 'media-uploader-test-');
        file_put_contents($this->tmpFile, 'fake-image-bytes');
    }

    protected function tearDown(): void
    {
        @unlink($this->tmpFile);
    }

    private function makeClient(MockHandler $mock): MediaUploaderClient
    {
        $httpClient = new Client(['handler' => HandlerStack::create($mock)]);

        return new MediaUploaderClient('https://example.test', 'key123', 'secret456', $httpClient);
    }

    public function testUploadFilePerformsPresignPutConfirmRoundTrip(): void
    {
        $mock = new MockHandler([
            new Response(201, [], json_encode([
                'mediaId' => 42,
                'uploadUrl' => 'https://r2.example.test/presigned-put',
                'method' => 'PUT',
                'requiredHeaders' => ['Content-Type' => 'image/png'],
                'objectKey' => '7/images/abc.png',
                'publicUrl' => 'https://media.example.test/7/images/abc.png',
                'expiresIn' => 300,
            ])),
            new Response(200),
            new Response(200, [], json_encode([
                'ok' => true,
                'mediaId' => 42,
                'publicUrl' => 'https://media.example.test/7/images/abc.png',
                'sizeBytes' => 17,
            ])),
        ]);

        $client = $this->makeClient($mock);
        $result = $client->uploadFile($this->tmpFile, 'image/png');

        $this->assertSame(42, $result['mediaId']);
        $this->assertSame('https://media.example.test/7/images/abc.png', $result['publicUrl']);
        $this->assertSame(17, $result['sizeBytes']);
    }

    public function testErrorResponseIsMappedToTypedException(): void
    {
        $mock = new MockHandler([
            new Response(429, [], json_encode(['error' => 'upload_quota_exceeded'])),
        ]);

        $client = $this->makeClient($mock);

        try {
            $client->issueUploadUrl('image/png', 1024);
            $this->fail('Expected a MediaUploaderException to be thrown.');
        } catch (MediaUploaderException $e) {
            $this->assertSame('upload_quota_exceeded', $e->errorCode());
            $this->assertSame(429, $e->httpStatus());
            $this->assertStringContainsString('daily upload limit', $e->getMessage());
        }
    }

    public function testUploadFileRejectsUnsupportedContentType(): void
    {
        $mock = new MockHandler([]);
        $client = $this->makeClient($mock);

        $this->expectException(MediaUploaderException::class);
        $client->uploadFile($this->tmpFile, 'application/pdf');
    }

    public function testUploadFileForwardsFolderInThePresignRequest(): void
    {
        $mock = new MockHandler([
            new Response(201, [], json_encode([
                'mediaId' => 42,
                'uploadUrl' => 'https://r2.example.test/presigned-put',
                'method' => 'PUT',
                'requiredHeaders' => ['Content-Type' => 'image/png'],
                'objectKey' => '7/poster-images/abc.png',
                'folder' => 'poster-images',
                'publicUrl' => 'https://media.example.test/7/poster-images/abc.png',
                'expiresIn' => 300,
            ])),
            new Response(200),
            new Response(200, [], json_encode([
                'ok' => true,
                'mediaId' => 42,
                'publicUrl' => 'https://media.example.test/7/poster-images/abc.png',
                'sizeBytes' => 17,
            ])),
        ]);

        $requestHistory = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requestHistory));
        $httpClient = new Client(['handler' => $stack]);
        $client = new MediaUploaderClient('https://example.test', 'key123', 'secret456', $httpClient);

        $client->uploadFile($this->tmpFile, 'image/png', 'poster-images');

        $presignBody = json_decode((string) $requestHistory[0]['request']->getBody(), true);
        $this->assertSame('poster-images', $presignBody['folder']);
    }

    public function testIssueUploadUrlOmitsFolderByDefault(): void
    {
        $requestHistory = [];
        $mock = new MockHandler([
            new Response(201, [], json_encode(['mediaId' => 1, 'uploadUrl' => 'https://r2.example.test/x'])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requestHistory));
        $httpClient = new Client(['handler' => $stack]);
        $client = new MediaUploaderClient('https://example.test', 'key123', 'secret456', $httpClient);

        $client->issueUploadUrl('image/png', 1024);

        $body = json_decode((string) $requestHistory[0]['request']->getBody(), true);
        $this->assertArrayHasKey('folder', $body);
        $this->assertNull($body['folder']);
    }
}
