<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a row of a long list keeps of its list behind ⋯ (Services\PuzzleRowMenus): the numbers of its lines, and what stands in
 * them in the places of the placeholders - only what one of these lines has a place for.
 */
readonly final class PuzzleRowMenu
{
    public function __construct(
        /** The numbers, space between; behind a `|` the ones an answer replaces (_dropdown_actions_stream.html.twig) */
        public string $lines,
        public null|string $itemId,
        public null|string $offerId,
        public null|string $loanId,
        public null|string $personId,
        public null|string $reservedFor,
        /** Who is on the other side of the loans that come back together, where the line says it */
        public null|string $loanWith,
        /** The name as a question says it, when that is not the whole one */
        public null|string $shortName,
    ) {
    }
}
