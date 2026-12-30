<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The player offers this puzzle in a whole box already. A puzzle is in one open offer of a player: neither alone nor in
 * another box until that offer is gone.
 */
final class PuzzleIsOfferedInBox extends ConflictHttpException
{
    public function __construct(
        readonly public string $puzzleId,
        readonly public string $puzzleName,
        readonly public string $listingId,
        readonly public string $boxName,
    ) {
        parent::__construct(sprintf('You already offer "%s" in the box "%s".', $puzzleName, $boxName));
    }

    public static function by(Puzzle $puzzle, SellSwapListItem $offer): self
    {
        return new self($puzzle->id->toString(), $puzzle->name, $offer->id->toString(), (string) $offer->boxName);
    }
}
