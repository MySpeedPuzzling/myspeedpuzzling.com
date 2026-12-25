<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PuzzleQa;

/**
 * One question with its answers as one viewer is shown them (docs/features/home-feed/phase-5-puzzle-qa.md "The
 * question"): answers ordered the asker's "This helped" first, then by players who solved the puzzle, then the rest -
 * each by Helpful, then oldest. A deleted question with live answers is a "Question deleted" tombstone, one whose asker
 * the viewer blocks is a "Hidden question" (no text, no author, no composer).
 */
readonly final class PuzzleQaQuestionPage
{
    /**
     * @param list<PuzzleQaEntryView> $answers
     */
    public function __construct(
        public PuzzleQaEntryView $question,
        public array $answers,
        public string $puzzleName,
        public string $manufacturerName,
        public int $piecesCount,
        public null|string $puzzleImage,
        public bool $viewerSolved,
        public null|float $puzzleImageRatio = null,
    ) {
    }

    public function viewerMayAnswer(): bool
    {
        return $this->question->isOwn === false && $this->question->isDeleted === false && $this->question->isHidden === false;
    }

    public function viewerMayEditQuestion(): bool
    {
        return $this->question->isOwn && $this->question->isDeleted === false && $this->question->answerCount === 0;
    }
}
