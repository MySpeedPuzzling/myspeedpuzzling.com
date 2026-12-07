<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CopyPhotos;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetOwnCopyPhotos;
use SpeedPuzzling\Web\Results\CopyPhotos\CopyPhotoSection;
use SpeedPuzzling\Web\Results\CopyPhotos\CopyPhotoView;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Services\OnlineRounds\S3QueryPresigner;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * THE way a photo of a player's own copy reaches a browser (docs/features/collections/home-collection/README.md
 * "Photos of your copy"): short-lived presigned GET URLs (URL_SECONDS) straight from object storage, minted for the
 * signed-in player and only for their own items - no player id is ever handed in, so there is nothing to pass the
 * wrong one into (CopyPhotosCoverageTest checks the signature). The objects never go through the images host.
 *
 * A request that minted URLs is answered `Cache-Control: private, no-store` (CopyPhotoUrlsCacheSubscriber), whatever
 * page included the section. With the flag `COPY_PHOTOS` off nothing is read at all.
 */
final class CopyPhotoUrls implements ResetInterface
{
    public const int URL_SECONDS = 900;

    private bool $minted = false;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetOwnCopyPhotos $getOwnCopyPhotos,
        readonly private S3QueryPresigner $presigner,
        readonly private OnlineMediaStores $stores,
        readonly private ClockInterface $clock,
        #[Autowire(param: 'copyPhotos')]
        readonly private bool $enabled,
    ) {
    }

    /**
     * The section of one collection item - null when the flag is off, nobody is signed in, or the item is not the
     * signed-in player's (never told apart).
     */
    public function ofCollectionItem(string $collectionItemId): null|CopyPhotoSection
    {
        if ($this->enabled === false) {
            return null;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return null;
        }

        $item = $this->getOwnCopyPhotos->ofCollectionItem($collectionItemId, $profile->playerId);

        if ($item === null) {
            return null;
        }

        // The owner's own section is on this answer - even an empty one: never a shared cache
        $this->minted = true;
        $now = $this->clock->now();
        $location = $this->stores->publicLocation(OnlineMediaStore::Primary);
        $sign = fn (string $key): string => $this->presigner->presign($location, 'GET', $key, [], $now, self::URL_SECONDS);

        return new CopyPhotoSection(
            collectionItemId: strtolower($collectionItemId),
            puzzleId: $item['puzzle_id'],
            puzzleName: $item['puzzle_name'],
            photos: array_map(
                static fn (array $photo): CopyPhotoView => new CopyPhotoView(
                    id: $photo['id'],
                    caption: $photo['caption'],
                    url: $sign($photo['path']),
                    thumbnailUrl: $sign($photo['thumbnail_path']),
                ),
                $item['photos'],
            ),
            urlsMintedAt: $now,
            urlsExpireAt: $now->modify('+' . self::URL_SECONDS . ' seconds'),
        );
    }

    /**
     * The signed-in player's photos of their copies of one puzzle (every item of theirs holding it, one per stored
     * object) - for the "Show on the listing" picker of their own listing form. Empty when the flag is off, nobody is
     * signed in or they hold none.
     *
     * @return list<CopyPhotoView>
     */
    public function ofOwnPuzzle(string $puzzleId): array
    {
        $playerId = $this->signedInPlayerId();

        if ($playerId === null) {
            return [];
        }

        return $this->views($this->getOwnCopyPhotos->ofOwnPuzzle($puzzleId, $playerId));
    }

    /**
     * The photos of one of the signed-in player's "Previously owned" entries - for its read-only sheet. Empty when the
     * flag is off, nobody is signed in, the entry is somebody else's (never told apart) or it holds none.
     *
     * @return list<CopyPhotoView>
     */
    public function ofPreviouslyOwnedPuzzle(string $previouslyOwnedPuzzleId): array
    {
        $playerId = $this->signedInPlayerId();

        if ($playerId === null) {
            return [];
        }

        return $this->views($this->getOwnCopyPhotos->ofPreviouslyOwnedPuzzle($previouslyOwnedPuzzleId, $playerId));
    }

    /**
     * Whether this request put the owner's photos (or their section) on its answer
     */
    public function hasMinted(): bool
    {
        return $this->minted;
    }

    private function signedInPlayerId(): null|string
    {
        if ($this->enabled === false) {
            return null;
        }

        return $this->retrieveLoggedUserProfile->getProfile()?->playerId;
    }

    /**
     * @param list<array{id: string, path: string, thumbnail_path: string, caption: null|string}> $photos
     * @return list<CopyPhotoView>
     */
    private function views(array $photos): array
    {
        // The owner's own photos are on this answer - even none asked for counts: never a shared cache
        $this->minted = true;

        if ($photos === []) {
            return [];
        }

        $now = $this->clock->now();
        $location = $this->stores->publicLocation(OnlineMediaStore::Primary);

        return array_map(
            fn (array $photo): CopyPhotoView => new CopyPhotoView(
                id: $photo['id'],
                caption: $photo['caption'],
                url: $this->presigner->presign($location, 'GET', $photo['path'], [], $now, self::URL_SECONDS),
                thumbnailUrl: $this->presigner->presign($location, 'GET', $photo['thumbnail_path'], [], $now, self::URL_SECONDS),
            ),
            $photos,
        );
    }

    public function reset(): void
    {
        $this->minted = false;
    }
}
