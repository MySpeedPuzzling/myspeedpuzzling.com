<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Value\ListingType;

/**
 * The puzzle a line from the site in a conversation is about ("reserved for you"). There is none while a competition keeps
 * the puzzle or its picture secret: the line is then only words.
 */
readonly final class ChatPuzzle
{
    public function __construct(
        public string $puzzleId,
        public string $name,
        public null|int $piecesCount,
        public null|string $brand,
        public null|string $image,
        public null|float $imageRatio,
        // What the listing asks for now, with the seller's currency; none once it was sold or removed
        public null|string $price,
    ) {
    }

    public static function fromPuzzle(null|Puzzle $puzzle, null|SellSwapListItem $listing, DateTimeImmutable $now): null|self
    {
        if ($puzzle === null || $puzzle->isImageHiddenAt($now)) {
            return null;
        }

        $settings = $listing?->player->sellSwapListSettings;

        return new self(
            puzzleId: $puzzle->id->toString(),
            name: $puzzle->name,
            piecesCount: $puzzle->piecesCount,
            brand: $puzzle->manufacturer?->name,
            image: $puzzle->image,
            imageRatio: $puzzle->imageRatio,
            price: self::price(
                $listing?->listingType->value,
                $listing?->price,
                $settings->customCurrency ?? ($settings?->currency !== 'custom' ? $settings?->currency : null),
            ),
        );
    }

    /** As over the conversation (messaging/_puzzle.html.twig): a swap and a gift have no price */
    public static function price(null|string $listingType, null|float $price, null|string $currency): null|string
    {
        if ($price === null || $price <= 0.0 || in_array($listingType, [ListingType::Free->value, ListingType::Swap->value], true)) {
            return null;
        }

        return trim($price . ' ' . $currency);
    }
}
