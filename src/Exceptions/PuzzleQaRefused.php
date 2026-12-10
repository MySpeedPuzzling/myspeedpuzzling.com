<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A write the rules refuse with a message the writer is shown (docs/features/home-feed/phase-5-puzzle-qa.md "Who may
 * write"): the text empty or too long, a second unanswered question on the puzzle, a tip without a solve, a muted
 * writer, an entry past its edit window. `$messageKey` is a translation key of the `puzzle_qa.error.*` family.
 */
final class PuzzleQaRefused extends \DomainException
{
    public function __construct(
        public readonly string $messageKey,
    ) {
        parent::__construct($messageKey);
    }
}
