<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\PuzzleIsOfferedInBox;
use SpeedPuzzling\Web\Exceptions\PuzzleIsReserved;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Why a puzzle or a box cannot be offered now, in the seller's language. Only its seller reads it.
 */
readonly final class RefusedOfferWords
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function of(PuzzleIsOfferedInBox|PuzzleIsReserved $refusal): string
    {
        return $refusal instanceof PuzzleIsOfferedInBox
            ? $this->translator->trans('puzzle_box.offer.already_in_box', ['%puzzle%' => $refusal->puzzleName, '%box%' => $refusal->boxName])
            : $this->translator->trans('puzzle_box.offer.puzzle_reserved', ['%puzzle%' => $refusal->puzzleName]);
    }
}
