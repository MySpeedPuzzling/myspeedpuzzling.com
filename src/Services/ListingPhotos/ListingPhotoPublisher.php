<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ListingPhotos;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\ListingPhotosLimitReached;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\PublishListingPhotos;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The listing form's photo step (docs/features/collections/home-collection/README.md "On a listing"): dispatched AFTER
 * the listing itself is saved, as its own message - a photo that can not be published never costs the seller the
 * listing they just typed. Answers null when it went through, else the translation key of what to tell the seller.
 */
readonly final class ListingPhotoPublisher
{
    public const string TOO_MANY = 'listing_photos.flash.too_many';
    public const string NOT_SAVED = 'listing_photos.flash.not_saved';

    public function __construct(
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param null|array{photos: list<string>, kept: list<string>} $submitted ListingPhotoPicker::submitted() - null = the
     *        form showed no picker, nothing is done
     */
    public function publish(null|array $submitted, string $playerId, null|string $listingId): null|string
    {
        if ($submitted === null) {
            return null;
        }

        if ($listingId === null) {
            return self::NOT_SAVED;
        }

        try {
            $this->messageBus->dispatch(new PublishListingPhotos(
                playerId: $playerId,
                sellSwapListItemId: $listingId,
                copyPhotoIds: $submitted['photos'],
                keptListingPhotoIds: $submitted['kept'],
            ));
        } catch (ListingPhotosLimitReached) {
            return self::TOO_MANY;
        } catch (CopyPhotoNotFound | SellSwapListItemNotFound) {
            // A photo removed or a listing sold in another tab meanwhile - nothing changed
            return self::NOT_SAVED;
        } catch (HandlerFailedException $exception) {
            // Object storage or the database failing - nothing changed, the seller can save again
            $this->logger->warning('The photos of a listing could not be published', [
                'exception' => $exception,
            ]);

            return self::NOT_SAVED;
        }

        return null;
    }
}
