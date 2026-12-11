<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\DismissQuestionForYou;
use SpeedPuzzling\Web\Repository\PuzzleQuestionAskRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Not now" on a question card (docs/features/home-feed/phase-5-puzzle-qa.md "The feed card"): the viewer's own ask row
 * only - an ask the viewer never got changes nothing
 */
#[AsMessageHandler]
readonly final class DismissQuestionForYouHandler
{
    public function __construct(
        private PuzzleQuestionAskRepository $puzzleQuestionAskRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DismissQuestionForYou $message): void
    {
        $this->puzzleQuestionAskRepository->find($message->questionId, $message->playerId)?->dismiss($this->clock->now());
    }
}
