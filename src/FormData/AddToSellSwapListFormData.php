<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use Symfony\Component\Validator\Constraints as Assert;

final class AddToSellSwapListFormData
{
    #[Assert\NotBlank(message: 'form_message.listing_type')]
    public null|ListingType $listingType = null;

    #[Assert\PositiveOrZero(message: 'form_message.price')]
    public null|float $price = null;

    #[Assert\NotBlank(message: 'form_message.puzzle_condition')]
    public null|PuzzleCondition $condition = null;

    #[Assert\Length(max: 500)]
    public null|string $comment = null;

    public bool $publishedOnMarketplace = true;

    /**
     * Competition ids - the "I'm bringing it to" checkboxes, only on the form when the seller goes to a marketplace event
     *
     * @var array<string>
     */
    public array $eventIds = [];
}
