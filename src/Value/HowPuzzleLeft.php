<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a puzzle left the player's home, kept on its "Previously owned" entry (previously_owned_puzzle.how,
 * docs/features/collections/home-collection/README.md "Selling and swapping").
 */
enum HowPuzzleLeft: string
{
    case Sold = 'sold';
    case Swapped = 'swapped';
    case GivenAway = 'given_away';

    /**
     * What the listing said it was for. A "Sell or swap" listing says nothing about what happened: the sold dialog asks
     * (sold / swapped), every other way of marking it sold (the bulk action, "Mark as sold to …" in a chat or a
     * listing request) takes `Sold`.
     */
    public static function fromListing(ListingType $listingType, null|self $chosenForBoth = null): self
    {
        return match ($listingType) {
            ListingType::Sell => self::Sold,
            ListingType::Swap => self::Swapped,
            ListingType::Free => self::GivenAway,
            ListingType::Both => $chosenForBoth === self::Swapped ? self::Swapped : self::Sold,
        };
    }
}
