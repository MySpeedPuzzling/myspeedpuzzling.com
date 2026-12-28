<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;

/**
 * "Kate asks about Hello Vinyl" - a question routed to the viewer, still needing help (docs/features/home-feed/
 * phase-5-puzzle-qa.md "The feed card"), read by GetQuestionsForYou. The asker is masked (no id) when private to the
 * viewer.
 */
readonly final class QuestionForYou
{
    public function __construct(
        public string $questionId,
        public FeedMember $asker,
        public string $puzzleId,
        public string $puzzleName,
        public null|string $puzzleImage,
        public int $piecesCount,
        public null|string $brandName,
        public string $content,
        public string $language,
        public int $answerCount,
        // The viewer's best solo time on the puzzle; null with $viewerSolved = a pair/team/relax solve ("You solved it")
        public null|int $viewerSeconds,
        public DateTimeImmutable $askedAt,
        // "Asked to you" only: the asker marked an answer "This helped" (the card never lists such a question)
        public bool $helpedAsker = false,
        // Answered by the viewer lately (GetQuestionsForYou::DONE_HOURS): Home shows the card's done state instead
        public bool $answeredByViewer = false,
    ) {
    }
}
