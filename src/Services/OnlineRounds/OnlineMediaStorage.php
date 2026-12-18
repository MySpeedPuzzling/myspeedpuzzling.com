<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Value\OnlineMediaObject;
use SpeedPuzzling\Web\Value\OnlineMediaObjectList;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\PresignedUpload;

/**
 * Evidence objects in object storage (docs/features/online-competitions/README.md §5.11): the phones upload straight to
 * it through presigned URLs - never through PHP - into the media's store (primary, or the second store while the
 * primary is down) under its object key.
 */
interface OnlineMediaStorage
{
    /**
     * The stored object's size and content type (VerifyOnlineMedia) - null when it is not there (yet)
     */
    public function inspect(OnlineEntryMedia $media): null|OnlineMediaObject;

    /**
     * One page of a store's objects under a prefix, in key order, after `$startAfter` (the orphan sweep)
     */
    public function listObjects(OnlineMediaStore $store, string $prefix, null|string $startAfter, int $limit): OnlineMediaObjectList;

    /**
     * Deletes objects of a store by key in one request - a key that is not there is no error
     *
     * @param list<string> $keys at most 1000
     * @return list<string> the keys the store failed to delete
     */
    public function deleteObjects(OnlineMediaStore $store, array $keys): array;

    /**
     * A presigned `PUT` for the media's store and key, signed for its content type and declared length
     */
    public function presignPut(OnlineEntryMedia $media): PresignedUpload;

    /**
     * A short-lived URL to look at the object (control room thumbnails, the review, a time-lapse video). With
     * `$downloadName` the store answers it as an attachment of that name (`response-content-disposition`, signed) - the
     * owner's "Download" of a time-lapse (venue.md §5); without it the browser plays or shows it
     */
    public function presignGet(OnlineEntryMedia $media, int $ttlSeconds, null|string $downloadName = null): string;

    /**
     * An object into a local file (the time-lapse renderer's chunks) - streamed, never held in memory
     *
     * @return int the bytes written
     */
    public function downloadTo(OnlineMediaStore $store, string $key, string $path): int;

    /**
     * A local file into a store under a key (the time-lapse renderer's video) - an object of that key is replaced
     *
     * @return int the bytes stored
     */
    public function storeFile(OnlineMediaStore $store, string $key, string $path, string $contentType): int;

    /**
     * The object's size in bytes - null when it is not there (yet)
     */
    public function head(OnlineEntryMedia $media): null|int;

    public function delete(OnlineEntryMedia $media): void;

    /**
     * Does the store answer? One cheap request through the server's own client - the circuit breaker asks before it
     * sends uploads back to a store that failed (OnlineStoreBreaker). An answer of the store, whatever it says about
     * the object, is true; no answer, or the store's own error (5xx), is false. Never throws.
     */
    public function probe(OnlineMediaStore $store): bool;
}
