<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use AsyncAws\Core\Exception\Http\ClientException;
use AsyncAws\S3\Exception\NoSuchKeyException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageSpan;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageTracing;
use SpeedPuzzling\Web\Value\ObjectStorageOperation;
use SpeedPuzzling\Web\Value\OnlineMediaObject;
use SpeedPuzzling\Web\Value\OnlineMediaObjectList;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\PresignedUpload;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Evidence in S3-compatible object storage (docs/features/online-competitions/README.md §5.11) - the media's store
 * (OnlineMediaStores) and its object key, as RegisterOnlineMediaHandler recorded them.
 * - presignPut(): a URL valid for PUT_LIFETIME_SECONDS, signed for the declared `Content-Type` and the exact
 *   `Content-Length` (the phone declares its blob's size; a browser sets the length from the blob) - the store refuses
 *   any other upload. Made for the store's public endpoint, without a request.
 * - presignGet(): a short-lived URL for a look (control room thumbnails, the review).
 * - head() / delete(): the server's own requests, through the store's server-side client.
 * - probe(): does the store answer at all (the circuit breaker, before it closes again).
 *
 * The server's own requests are spans in the Sentry trace (ObjectStorageTracing); a presigned URL is made without one.
 */
final readonly class S3OnlineMediaStorage implements OnlineMediaStorage
{
    // Long enough for a slow upload to start, short enough that a URL leaking from a phone is soon worthless
    public const int PUT_LIFETIME_SECONDS = 300;
    // What probe() asks for - a key nobody writes
    public const string PROBE_KEY = 'online/.store-probe';

    public function __construct(
        private OnlineMediaStores $stores,
        private S3QueryPresigner $presigner,
        private ClockInterface $clock,
        private ObjectStorageTracing $tracing,
    ) {
    }

    public function presignPut(OnlineEntryMedia $media): PresignedUpload
    {
        $now = $this->clock->now();
        $headers = [
            'Content-Type' => $media->contentType,
            'Content-Length' => (string) $media->declaredBytes,
        ];

        return new PresignedUpload(
            url: $this->presigner->presign(
                $this->stores->publicLocation($media->store),
                'PUT',
                $media->objectKey,
                $headers,
                $now,
                self::PUT_LIFETIME_SECONDS,
            ),
            headers: $headers,
            expiresAtMs: RoundClock::milliseconds($now) + self::PUT_LIFETIME_SECONDS * 1000,
            store: $media->store,
        );
    }

    public function presignGet(OnlineEntryMedia $media, int $ttlSeconds, null|string $downloadName = null): string
    {
        return $this->presigner->presign(
            $this->stores->publicLocation($media->store),
            'GET',
            $media->objectKey,
            [],
            $this->clock->now(),
            $ttlSeconds,
            $downloadName === null ? [] : ['response-content-disposition' => self::attachment($downloadName)],
        );
    }

    public function downloadTo(OnlineMediaStore $store, string $key, string $path): int
    {
        return $this->tracing->trace(ObjectStorageOperation::ReadStream, $key, function () use ($store, $key, $path): int {
            $result = $this->stores->client($store)->getObject([
                'Bucket' => $this->stores->bucket($store),
                'Key' => $key,
            ]);

            $file = fopen($path, 'wb');

            if ($file === false) {
                throw new \RuntimeException('The local file for an online media object could not be opened.');
            }

            $bytes = 0;

            try {
                foreach ($result->getBody()->getChunks() as $chunk) {
                    $written = fwrite($file, $chunk);
                    $bytes += $written === false ? 0 : $written;
                }
            } finally {
                fclose($file);
            }

            return $bytes;
        });
    }

    public function storeFile(OnlineMediaStore $store, string $key, string $path, string $contentType): int
    {
        return $this->tracing->trace(ObjectStorageOperation::WriteStream, $key, function () use ($store, $key, $path, $contentType): int {
            $bytes = filesize($path);
            $file = fopen($path, 'rb');

            if ($file === false || $bytes === false) {
                throw new \RuntimeException('The local file for an online media object could not be read.');
            }

            try {
                $this->stores->client($store)->putObject([
                    'Bucket' => $this->stores->bucket($store),
                    'Key' => $key,
                    'Body' => $file,
                    'ContentLength' => $bytes,
                    'ContentType' => $contentType,
                ])->resolve();
            } finally {
                if (is_resource($file)) {
                    fclose($file);
                }
            }

            return $bytes;
        });
    }

    /**
     * `attachment` with an ASCII fallback and the UTF-8 name (RFC 6266) - quotes, slashes and control characters out
     */
    private static function attachment(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '', $name);
        $ascii = (string) preg_replace('/[^A-Za-z0-9._ -]+/', '-', $name);

        return sprintf('attachment; filename="%s"; filename*=UTF-8\'\'%s', $ascii !== '' ? $ascii : 'timelapse.mp4', rawurlencode($name !== '' ? $name : 'timelapse.mp4'));
    }

    public function head(OnlineEntryMedia $media): null|int
    {
        return $this->inspect($media)?->bytes;
    }

    public function inspect(OnlineEntryMedia $media): null|OnlineMediaObject
    {
        return $this->tracing->trace(ObjectStorageOperation::Metadata, $media->objectKey, function () use ($media): null|OnlineMediaObject {
            $result = $this->stores->client($media->store)->headObject([
                'Bucket' => $this->stores->bucket($media->store),
                'Key' => $media->objectKey,
            ]);

            try {
                $result->resolve();
            } catch (NoSuchKeyException) {
                return null;
            }

            $bytes = $result->getContentLength();

            if ($bytes === null) {
                return null;
            }

            return new OnlineMediaObject($media->objectKey, $bytes, $result->getContentType(), $result->getLastModified());
        });
    }

    /**
     * A HEAD of PROBE_KEY - never written, so the store answers 404 (or 403 without list rights): needs no permission
     * the server does not have already. Any 4xx is the store answering; a 5xx, a timeout, a refused connection is not.
     */
    public function probe(OnlineMediaStore $store): bool
    {
        return $this->tracing->trace(ObjectStorageOperation::Probe, self::PROBE_KEY, function (ObjectStorageSpan $span) use ($store): bool {
            try {
                $this->stores->client($store)->headObject([
                    'Bucket' => $this->stores->bucket($store),
                    'Key' => self::PROBE_KEY,
                ])->resolve();
            } catch (ClientException) {
                // NoSuchKeyException (404) included - an answer
                return true;
            } catch (\Throwable $exception) {
                $span->storageFailed($exception);

                return false;
            }

            return true;
        });
    }

    public function delete(OnlineEntryMedia $media): void
    {
        $this->tracing->trace(ObjectStorageOperation::Delete, $media->objectKey, function () use ($media): void {
            // A key that is not there (never uploaded, deleted before) is no error in S3
            $this->stores->client($media->store)->deleteObject([
                'Bucket' => $this->stores->bucket($media->store),
                'Key' => $media->objectKey,
            ])->resolve();
        });
    }

    public function listObjects(OnlineMediaStore $store, string $prefix, null|string $startAfter, int $limit): OnlineMediaObjectList
    {
        return $this->tracing->trace(ObjectStorageOperation::List, $prefix, function () use ($store, $prefix, $startAfter, $limit): OnlineMediaObjectList {
            $input = [
                'Bucket' => $this->stores->bucket($store),
                'Prefix' => $prefix,
                'MaxKeys' => max(1, min(1000, $limit)),
            ];

            if ($startAfter !== null) {
                $input['StartAfter'] = $startAfter;
            }

            $result = $this->stores->client($store)->listObjectsV2($input);
            $objects = [];

            // This page only - the result would fetch every following page by itself
            foreach ($result->getContents(true) as $object) {
                $key = $object->getKey();

                if ($key === null) {
                    continue;
                }

                $objects[] = new OnlineMediaObject($key, (int) $object->getSize(), null, $object->getLastModified());
            }

            $last = $objects === [] ? null : $objects[count($objects) - 1]->key;

            return new OnlineMediaObjectList($objects, $result->getIsTruncated() === true ? $last : null);
        });
    }

    public function deleteObjects(OnlineMediaStore $store, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return $this->tracing->trace(ObjectStorageOperation::DeleteMany, $keys[0], function () use ($store, $keys): array {
            $result = $this->stores->client($store)->deleteObjects([
                'Bucket' => $this->stores->bucket($store),
                'Delete' => [
                    'Objects' => array_map(static fn (string $key): array => ['Key' => $key], $keys),
                    // Only the failures come back
                    'Quiet' => true,
                ],
            ]);

            $failed = [];

            foreach ($result->getErrors() as $error) {
                $key = $error->getKey();

                if ($key !== null) {
                    $failed[] = $key;
                }
            }

            return $failed;
        });
    }
}
