<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Message\WritePuzzleTip;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaWriteGate;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A tip on a puzzle (docs/features/home-feed/phase-5-puzzle-qa.md "Tip rule"): only a player who solved it (checked when
 * written, also when changed - never re-checked when read); one live tip per player and puzzle, so a second one changes
 * the first.
 */
#[AsMessageHandler]
readonly final class WritePuzzleTipHandler
{
    public function __construct(
        private PuzzleQaWriteGate $gate,
        private GetPuzzleQaWriteContext $context,
        private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        private PuzzleRepository $puzzleRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(WritePuzzleTip $message): void
    {
        $author = $this->gate->writer($message->playerId, $message->puzzleId);
        $text = $this->gate->text($message->text, PuzzleQaKind::Tip);
        $language = $this->gate->language($message->language, $author);
        $this->gate->solved($message->playerId, $message->puzzleId);
        $now = $this->clock->now();

        $existingId = $this->context->liveTipOf($message->playerId, $message->puzzleId);

        if ($existingId !== null) {
            $this->puzzleQaEntryRepository->get($existingId)->edit($text, $language, $now);

            return;
        }

        $this->puzzleQaEntryRepository->save(new PuzzleQaEntry(
            id: Uuid::fromString($message->entryId),
            kind: PuzzleQaKind::Tip,
            puzzle: $this->puzzleRepository->get($message->puzzleId),
            player: $author,
            language: $language,
            content: $text->value,
            createdAt: $now,
        ));
    }
}
