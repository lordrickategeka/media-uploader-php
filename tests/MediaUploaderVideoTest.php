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

class MediaUploaderVideoTest extends TestCase
{
    private string $tmpFile;

    protected function setUp(): void
    {
        // Two 16 MiB-part-sized chunks' worth of bytes isn't necessary here —
        // uploadVideo() trusts the server's partSizeBytes/parts list from the
        // initiate response, it doesn't recompute part boundaries itself.
        $this->tmpFile = tempnam(sys_get_temp_dir(), 'media-uploader-video-test-');
        file_put_contents($this->tmpFile, str_repeat('x', 32));
    }

    protected function tearDown(): void
    {
        @unlink($this->tmpFile);
    }

    private function makeClient(MockHandler $mock, array &$requestHistory = []): MediaUploaderClient
    {
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requestHistory));
        $httpClient = new Client(['handler' => $stack]);

        return new MediaUploaderClient('https://example.test', 'key123', 'secret456', $httpClient);
    }

    public function testUploadVideoPerformsFullMultipartRoundTrip(): void
    {
        $mock = new MockHandler([
            new Response(201, [], json_encode([
                'mediaId' => 42,
                'uploadId' => 'b2-upload-1',
                'objectKey' => '7/videos/abc.mp4',
                'partSizeBytes' => 16,
                'totalParts' => 2,
                'parts' => [
                    ['partNumber' => 1, 'uploadUrl' => 'https://b2.example.test/part1'],
                    ['partNumber' => 2, 'uploadUrl' => 'https://b2.example.test/part2'],
                ],
                'method' => 'PUT',
                'requiredHeaders' => ['Content-Type' => 'video/mp4'],
                'originalFilename' => basename($this->tmpFile),
                'folder' => 'vod',
                'expiresIn' => 3600,
            ])),
            new Response(200, ['ETag' => '"etag-part-1"']),
            new Response(200, ['ETag' => '"etag-part-2"']),
            new Response(200, [], json_encode([
                'ok' => true,
                'mediaId' => 42,
                'publicUrl' => 'https://videos.example.test/7/vod/abc.mp4',
                'originalFilename' => basename($this->tmpFile),
                'sizeBytes' => 32,
            ])),
        ]);

        $progressCalls = [];
        $client = $this->makeClient($mock);
        $result = $client->uploadVideo($this->tmpFile, [
            'contentType' => 'video/mp4',
            'folder' => 'vod',
            'onProgress' => function (float $fraction) use (&$progressCalls) {
                $progressCalls[] = $fraction;
            },
        ]);

        $this->assertSame(42, $result['mediaId']);
        $this->assertSame('https://videos.example.test/7/vod/abc.mp4', $result['publicUrl']);
        $this->assertSame(32, $result['sizeBytes']);
        $this->assertCount(2, $progressCalls);
        $this->assertEqualsWithDelta(1.0, max($progressCalls), 0.001);
    }

    public function testUploadVideoInfersContentTypeFromExtension(): void
    {
        $mp4Path = sys_get_temp_dir() . '/media-uploader-video-test-' . uniqid() . '.mp4';
        file_put_contents($mp4Path, 'fake-video-bytes');

        try {
            $requestHistory = [];
            $mock = new MockHandler([
                new Response(201, [], json_encode([
                    'mediaId' => 1,
                    'partSizeBytes' => 100,
                    'parts' => [['partNumber' => 1, 'uploadUrl' => 'https://b2.example.test/part1']],
                    'requiredHeaders' => ['Content-Type' => 'video/mp4'],
                ])),
                new Response(200, ['ETag' => '"etag-1"']),
                new Response(200, [], json_encode(['ok' => true, 'mediaId' => 1])),
            ]);
            $client = $this->makeClient($mock, $requestHistory);
            $client->uploadVideo($mp4Path);

            $initiateBody = json_decode((string) $requestHistory[0]['request']->getBody(), true);
            $this->assertSame('video/mp4', $initiateBody['contentType']);
        } finally {
            @unlink($mp4Path);
        }
    }

    public function testUploadVideoRejectsUnsupportedContentType(): void
    {
        $mock = new MockHandler([]);
        $client = $this->makeClient($mock);

        $this->expectException(MediaUploaderException::class);
        $client->uploadVideo($this->tmpFile, ['contentType' => 'application/pdf']);
    }

    public function testUploadVideoAbortsOnPartFailure(): void
    {
        $requestHistory = [];
        $mock = new MockHandler([
            new Response(201, [], json_encode([
                'mediaId' => 42,
                'partSizeBytes' => 16,
                'parts' => [
                    ['partNumber' => 1, 'uploadUrl' => 'https://b2.example.test/part1'],
                    ['partNumber' => 2, 'uploadUrl' => 'https://b2.example.test/part2'],
                ],
                'requiredHeaders' => ['Content-Type' => 'video/mp4'],
            ])),
            new Response(200, ['ETag' => '"etag-part-1"']),
            new Response(500), // part 2 fails
            new Response(200, [], json_encode(['ok' => true])), // abort
        ]);
        $client = $this->makeClient($mock, $requestHistory);

        try {
            $client->uploadVideo($this->tmpFile, ['contentType' => 'video/mp4', 'concurrency' => 1]);
            $this->fail('Expected an exception when a part upload fails.');
        } catch (\Throwable) {
            // expected — assert the abort call happened below regardless of exception type
        }

        $abortRequest = $requestHistory[3]['request'] ?? null;
        $this->assertNotNull($abortRequest, 'Expected a 4th request (the abort call).');
        $this->assertStringContainsString('/video/multipart/42/abort', (string) $abortRequest->getUri());
    }

    public function testUploadVideoWithTranscodePollsUntilCompleted(): void
    {
        $mock = new MockHandler([
            new Response(201, [], json_encode([
                'mediaId' => 42,
                'partSizeBytes' => 32,
                'parts' => [['partNumber' => 1, 'uploadUrl' => 'https://b2.example.test/part1']],
                'requiredHeaders' => ['Content-Type' => 'video/mp4'],
            ])),
            new Response(200, ['ETag' => '"etag-1"']),
            new Response(200, [], json_encode(['ok' => true, 'mediaId' => 42])),
            new Response(202, [], json_encode(['jobId' => 7, 'status' => 'queued'])),
            new Response(200, [], json_encode(['jobId' => 7, 'status' => 'processing'])),
            new Response(200, [], json_encode([
                'jobId' => 7,
                'status' => 'completed',
                'outputUrl' => 'https://videos.example.test/7/vod/hls/42/master.m3u8',
            ])),
        ]);
        $client = $this->makeClient($mock);

        $result = $client->uploadVideo($this->tmpFile, [
            'contentType' => 'video/mp4',
            'transcode' => true,
            'pollIntervalMs' => 1,
        ]);

        $this->assertSame('completed', $result['transcode']['status']);
        $this->assertSame(
            'https://videos.example.test/7/vod/hls/42/master.m3u8',
            $result['transcode']['outputUrl'],
        );
    }

    public function testVideoErrorResponseIsMappedToTypedException(): void
    {
        $mock = new MockHandler([
            new Response(409, [], json_encode(['error' => 'video_not_confirmed'])),
        ]);
        $client = $this->makeClient($mock);

        try {
            $client->requestTranscode(42);
            $this->fail('Expected a MediaUploaderException to be thrown.');
        } catch (MediaUploaderException $e) {
            $this->assertSame('video_not_confirmed', $e->errorCode());
            $this->assertSame(409, $e->httpStatus());
            $this->assertStringContainsString('confirmed upload', $e->getMessage());
        }
    }

    public function testListVideosAndDeleteVideoBatch(): void
    {
        $requestHistory = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                ['mediaId' => 1, 'objectKey' => '7/videos/a.mp4', 'status' => 'confirmed'],
                ['mediaId' => 2, 'objectKey' => '7/videos/b.mp4', 'status' => 'pending'],
            ])),
            new Response(200, [], json_encode(['deleted' => [1, 2], 'errors' => []])),
        ]);
        $client = $this->makeClient($mock, $requestHistory);

        $videos = $client->listVideos();
        $this->assertCount(2, $videos);

        $result = $client->deleteVideoBatch([1, 2]);
        $this->assertSame([1, 2], $result['deleted']);

        $deleteBody = json_decode((string) $requestHistory[1]['request']->getBody(), true);
        $this->assertSame([1, 2], $deleteBody['mediaIds']);
    }
}
