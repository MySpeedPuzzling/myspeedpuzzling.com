<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PuzzleQaHelpful;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Message\MarkPuzzleQaHelpful;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Repository\PuzzleQaHelpfulRepository;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaNotifications;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Helpful" on or off (docs/features/home-feed/phase-5-puzzle-qa.md D-helpful): an answer or a tip the player is shown,
 * never their own, never a question. The asker's mark on an answer tells its author (once per answer, ever).
 */
#[AsMessageHandler]
readonly final class MarkPuzzleQaHelpfulHandler
{
    public function __construct(
        private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        private PuzzleQaHelpfulRepository $puzzleQaHelpfulRepository,
        private PlayerRepository $playerRepository,
        private GetPuzzleQa $getPuzzleQa,
        private PuzzleQaFeature $puzzleQaFeature,
        private PuzzleQaNotifications $notifications,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(MarkPuzzleQaHelpful $message): void
    {
        $player = $this->playerRepository->get($message->playerId);

        if ($this->puzzleQaFeature->isOnFor($player->isAdmin) === false) {
            throw new PuzzleQaNotWritable();
        }

        $entry = $this->puzzleQaEntryRepository->get($message->entryId);

        if (
            $entry->kind === PuzzleQaKind::Question
            || $entry->isWrittenBy($message->playerId)
            || $this->getPuzzleQa->isShownTo($entry->id->toString(), $message->playerId) === false
        ) {
            throw new PuzzleQaNotWritable();
        }

        $existing = $this->puzzleQaHelpfulRepository->find($entry->id->toString(), $message->playerId);

        if ($message->on === false) {
            if ($existing !== null) {
                $this->puzzleQaHelpfulRepository->delete($existing);
            }

            return;
        }

        if ($existing !== null) {
            return;
        }

        $this->puzzleQaHelpfulRepository->save(new PuzzleQaHelpful($entry, $player, $this->clock->now()));

        if ($entry->question !== null && $entry->question->isWrittenBy($message->playerId)) {
            $this->notifications->markedHelpful($entry, $message->playerId);
        }
    }
}
