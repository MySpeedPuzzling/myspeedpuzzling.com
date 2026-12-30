<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The player offers this puzzle alone and promised it to somebody: a box can not take it along.
 */
final class PuzzleIsReserved extends ConflictHttpException
{
    public function __construct(
        readonly public string $puzzleId,
        readonly public string $puzzleName,
        readonly public string $listingId,
    ) {
        parent::__construct(sprintf('Your offer of "%s" is reserved.', $puzzleName));
    }

    public static function by(Puzzle $puzzle, SellSwapListItem $offer): self
    {
        return new self($puzzle->id->toString(), $puzzle->name, $offer->id->toString());
    }
}
