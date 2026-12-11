<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleQa;

/**
 * The puzzle page's "Tips and questions" for one viewer (docs/features/home-feed/phase-5-puzzle-qa.md "The puzzle page"):
 * the counts of what the viewer is shown, up to 3 tips and 3 questions. A guest reads the anonymous view instead
 * (`guestTips`, `guestQuestions` - answered questions only, no names; "As built: the guest view").
 */
readonly final class PuzzleQaSection
{
    public const int SHOWN = 3;

    /**
     * @param list<PuzzleQaEntryView> $tips
     * @param list<PuzzleQaEntryView> $questions
     * @param list<PuzzleQaGuestEntry> $guestTips
     * @param list<PuzzleQaGuestEntry> $guestQuestions
     */
    public function __construct(
        public string $puzzleId,
        public int $tipsCount,
        public int $questionsCount,
        public array $tips = [],
        public array $questions = [],
        public null|string $ownTipId = null,
        public bool $isGuest = false,
        public array $guestTips = [],
        public array $guestQuestions = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->tipsCount === 0 && $this->questionsCount === 0;
    }
}
