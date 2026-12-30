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
        // Null = a whole box: `name` is its name, and nothing of its first puzzle is here
        public null|string $puzzleId,
        public string $name,
        public null|int $piecesCount,
        public null|string $brand,
        public null|string $image,
        public null|float $imageRatio,
        // What the listing asks for now; none once it was sold or removed. Written by the template, in the reader's language
        public null|float $price,
        public null|string $currency,
        public null|OfferedBox $box = null,
    ) {
    }

    public static function ofBox(OfferedBox $box, null|float $price, null|string $currency): self
    {
        return new self(
            puzzleId: null,
            name: $box->name,
            piecesCount: null,
            brand: null,
            image: null,
            imageRatio: null,
            price: $price,
            currency: $currency,
            box: $box,
        );
    }

    public static function fromPuzzle(null|Puzzle $puzzle, null|SellSwapListItem $listing, DateTimeImmutable $now, null|OfferedBox $box = null): null|self
    {
        $settings = $listing?->player->sellSwapListSettings;
        $price = self::price($listing?->listingType->value, $listing?->price);
        $currency = $settings->customCurrency ?? ($settings?->currency !== 'custom' ? $settings?->currency : null);

        if ($box !== null) {
            return self::ofBox($box, $price, $currency);
        }

        if ($puzzle === null || $puzzle->isImageHiddenAt($now)) {
            return null;
        }

        return new self(
            puzzleId: $puzzle->id->toString(),
            name: $puzzle->name,
            piecesCount: $puzzle->piecesCount,
            brand: $puzzle->manufacturer?->name,
            image: $puzzle->image,
            imageRatio: $puzzle->imageRatio,
            price: $price,
            currency: $currency,
        );
    }

    /** As over the conversation (messaging/_puzzle.html.twig): a swap and a gift have no price */
    public static function price(null|string $listingType, null|float $price): null|float
    {
        if ($price === null || $price <= 0.0 || in_array($listingType, [ListingType::Free->value, ListingType::Swap->value], true)) {
            return null;
        }

        return $price;
    }
}
