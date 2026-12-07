<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Services\Card\CardVersion;
use SpeedPuzzling\Web\Services\PreferredLocale;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * What a gallery's preview card shows (docs/features/galleries.md §5.3) - read by GetSharedResultPhotos::
 * cardFactsOfGallery(), the same for everybody. The page puts the card's version in its og:image, the card controller
 * draws from the same facts: a reset link, other photos or other counts are a new URL at once.
 */
readonly final class GalleryCardFacts
{
    /**
     * @param list<string> $photoPaths the card's photos, cover first (PhotoCollageCard::MAX_PHOTOS at most)
     */
    public function __construct(
        public GalleryView $gallery,
        public array $photoPaths,
        public int $photos,
        public int $puzzles,
        public int $pieces,
    ) {
    }

    public function ownerDisplayName(): string
    {
        return PlayerDisplayName::of($this->gallery->ownerName, $this->gallery->ownerCode);
    }

    /**
     * The language the card is drawn in: the owner's (the person who shares it), English when they have none
     */
    public function locale(): string
    {
        $locale = $this->gallery->ownerLocale;

        return is_string($locale) && in_array($locale, PreferredLocale::LOCALES, true) ? $locale : 'en';
    }

    public function version(): string
    {
        return CardVersion::of(
            $this->gallery->shareToken,
            $this->gallery->title,
            $this->ownerDisplayName(),
            $this->locale(),
            $this->photoPaths,
            [$this->photos, $this->puzzles, $this->pieces],
        );
    }
}
