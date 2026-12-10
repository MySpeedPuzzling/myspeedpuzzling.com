<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The text of a question, an answer or a tip (docs/features/home-feed/phase-5-puzzle-qa.md "Text"): the comments' rules
 * (ResultCommentText::normalise() - plain text, trimmed, control characters except a new line removed, runs of blank
 * lines collapsed) with the kind's own maximum. Printed with Twig auto-escape + nl2br - never |raw.
 */
readonly final class PuzzleQaText
{
    private function __construct(
        public string $value,
    ) {
    }

    /**
     * Null when nothing is left after normalising, or when it is too long for the kind
     */
    public static function tryFrom(string $typed, PuzzleQaKind $kind): null|self
    {
        $text = ResultCommentText::normalise($typed);

        if ($text === '' || mb_strlen($text) > $kind->maxLength()) {
            return null;
        }

        return new self($text);
    }

    public static function isTooLong(string $typed, PuzzleQaKind $kind): bool
    {
        return mb_strlen(ResultCommentText::normalise($typed)) > $kind->maxLength();
    }
}
