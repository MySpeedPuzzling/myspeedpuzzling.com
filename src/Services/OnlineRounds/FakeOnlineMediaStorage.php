<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Value\OnlineMediaObject;
use SpeedPuzzling\Web\Value\OnlineMediaObjectList;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\PresignedUpload;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Object storage without object storage - the test environment's OnlineMediaStorage (config/services_test.php). Its
 * URLs lead nowhere (`.invalid`); a test plays the phone's upload with upload(), puts any other object with put()
 * (the orphan sweep's leftovers) and reads deletions from deleted(); takeDown() makes a store fail its probe(), probes()
 * lists them; failEveryRequest() makes listing and deleting throw.
 *
 * Deliberately not reset between requests of one kernel (like InMemoryApiUsageCounter): an upload a test made must
 * still be there for the request that verifies it.
 */
final class FakeOnlineMediaStorage implements OnlineMediaStorage
{
    public const string BASE_URL = 'https://online-media.invalid';
    public const int PUT_LIFETIME_SECONDS = 900;

    /** @var array<string, array{bytes: int, contentType: string, modifiedAt: DateTimeImmutable}> "store/key" => object */
    private array $objects = [];

    /** @var array<string, string> "store/key" => the object's bytes, for the objects written with them */
    private array $contents = [];

    /** @var list<string> "store/key" of every deleted object, in order */
    private array $deleted = [];

    /** @var array<string, true> stores whose probe fails (store value => true) */
    private array $down = [];

    /** @var list<string> the store of every probe, in order */
    private array $probes = [];

    private bool $failing = false;

    public function __construct(
        private readonly ClockInterface $clock,
    ) {
    }

    public function presignPut(OnlineEntryMedia $media): PresignedUpload
    {
        return new PresignedUpload(
            url: self::BASE_URL . '/' . self::address($media->store, $media->objectKey) . '?X-Fake-Signature=put',
            headers: [
                'Content-Type' => $media->contentType,
                'Content-Length' => (string) $media->declaredBytes,
            ],
            expiresAtMs: RoundClock::milliseconds($this->clock->now()) + self::PUT_LIFETIME_SECONDS * 1000,
            store: $media->store,
        );
    }

    public function presignGet(OnlineEntryMedia $media, int $ttlSeconds, null|string $downloadName = null): string
    {
        return self::BASE_URL . '/' . self::address($media->store, $media->objectKey) . '?X-Fake-Signature=get&X-Fake-Expires=' . $ttlSeconds
            . ($downloadName === null ? '' : '&response-content-disposition=' . rawurlencode('attachment; filename="' . $downloadName . '"'));
    }

    public function downloadTo(OnlineMediaStore $store, string $key, string $path): int
    {
        if ($this->failing) {
            throw new \RuntimeException('The fake object storage fails every request.');
        }

        $address = self::address($store, $key);

        if (!isset($this->objects[$address])) {
            throw new \RuntimeException('No such object in the fake object storage.');
        }

        $content = $this->contents[$address] ?? str_repeat("\0", $this->objects[$address]['bytes']);
        file_put_contents($path, $content);

        return strlen($content);
    }

    public function storeFile(OnlineMediaStore $store, string $key, string $path, string $contentType): int
    {
        if ($this->failing) {
            throw new \RuntimeException('The fake object storage fails every request.');
        }

        $content = (string) file_get_contents($path);
        $this->put($store, $key, strlen($content), $contentType);
        $this->contents[self::address($store, $key)] = $content;

        return strlen($content);
    }

    /**
     * An object with its bytes (a time-lapse chunk the renderer downloads)
     */
    public function putContent(OnlineMediaStore $store, string $key, string $content, string $contentType = 'application/octet-stream'): void
    {
        $this->put($store, $key, strlen($content), $contentType);
        $this->contents[self::address($store, $key)] = $content;
    }

    /**
     * The bytes of an object storeFile() or putContent() wrote - null when there are none
     */
    public function contentOf(OnlineMediaStore $store, string $key): null|string
    {
        return isset($this->objects[self::address($store, $key)]) ? $this->contents[self::address($store, $key)] ?? null : null;
    }

    public function head(OnlineEntryMedia $media): null|int
    {
        return $this->inspect($media)?->bytes;
    }

    public function inspect(OnlineEntryMedia $media): null|OnlineMediaObject
    {
        $object = $this->objects[self::address($media->store, $media->objectKey)] ?? null;

        return $object === null ? null : new OnlineMediaObject($media->objectKey, $object['bytes'], $object['contentType'], $object['modifiedAt']);
    }

    public function delete(OnlineEntryMedia $media): void
    {
        $this->deleteObjects($media->store, [$media->objectKey]);
    }

    public function listObjects(OnlineMediaStore $store, string $prefix, null|string $startAfter, int $limit): OnlineMediaObjectList
    {
        if ($this->failing) {
            throw new \RuntimeException('The fake store fails (failEveryRequest())');
        }

        $keys = [];

        foreach (array_keys($this->objects) as $address) {
            [$objectStore, $key] = explode('/', $address, 2);

            if ($objectStore === $store->value && str_starts_with($key, $prefix) && ($startAfter === null || strcmp($key, $startAfter) > 0)) {
                $keys[] = $key;
            }
        }

        sort($keys, SORT_STRING);
        $page = array_slice($keys, 0, $limit);
        $objects = [];

        foreach ($page as $key) {
            $object = $this->objects[self::address($store, $key)];
            $objects[] = new OnlineMediaObject($key, $object['bytes'], $object['contentType'], $object['modifiedAt']);
        }

        $last = $page === [] ? null : $page[count($page) - 1];

        return new OnlineMediaObjectList($objects, count($keys) > count($page) ? $last : null);
    }

    public function deleteObjects(OnlineMediaStore $store, array $keys): array
    {
        if ($this->failing) {
            throw new \RuntimeException('The fake store fails (failEveryRequest())');
        }

        foreach ($keys as $key) {
            unset($this->objects[self::address($store, $key)]);
            $this->deleted[] = self::address($store, $key);
        }

        return [];
    }

    public function probe(OnlineMediaStore $store): bool
    {
        $this->probes[] = $store->value;

        return isset($this->down[$store->value]) === false;
    }

    /**
     * Listing and deleting throw (true) - a store that is down for the deletions - or work again (false)
     */
    public function failEveryRequest(bool $failing = true): void
    {
        $this->failing = $failing;
    }

    /**
     * The store does not answer its probe (true) - or answers again (false)
     */
    public function takeDown(OnlineMediaStore $store, bool $down = true): void
    {
        if ($down) {
            $this->down[$store->value] = true;
        } else {
            unset($this->down[$store->value]);
        }
    }

    /**
     * @return list<string> the store of every probe, in order
     */
    public function probes(): array
    {
        return $this->probes;
    }

    /**
     * The phone's PUT: the object is there now, with this size (and type - the declared one unless given)
     */
    public function upload(OnlineEntryMedia $media, null|int $bytes = null, null|string $contentType = null): void
    {
        $this->put($media->store, $media->objectKey, $bytes ?? $media->declaredBytes, $contentType ?? $media->contentType);
    }

    /**
     * Any object, as if somebody wrote it at that moment (an evidence object whose row is gone)
     */
    public function put(OnlineMediaStore $store, string $key, int $bytes, string $contentType = 'image/jpeg', null|DateTimeImmutable $modifiedAt = null): void
    {
        $this->objects[self::address($store, $key)] = [
            'bytes' => $bytes,
            'contentType' => $contentType,
            'modifiedAt' => $modifiedAt ?? $this->clock->now(),
        ];
    }

    /**
     * @return list<string> "store/key" of every deleted object, in order
     */
    public function deleted(): array
    {
        return $this->deleted;
    }

    private static function address(OnlineMediaStore $store, string $key): string
    {
        return $store->value . '/' . $key;
    }
}
