<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Message\AskPuzzleQuestion;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaWriteGate;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A question about a puzzle (docs/features/home-feed/phase-5-puzzle-qa.md "Who may write"): the gate (flag for the
 * asker, not muted, the puzzle approved and not secret, the text, the language), then one unanswered question per puzzle
 * and asker (D-open-question). Routing is the next message - the controller's second dispatch.
 */
#[AsMessageHandler]
readonly final class AskPuzzleQuestionHandler
{
    public function __construct(
        private PuzzleQaWriteGate $gate,
        private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        private PuzzleRepository $puzzleRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(AskPuzzleQuestion $message): void
    {
        $author = $this->gate->writer($message->playerId, $message->puzzleId);
        $text = $this->gate->text($message->text, PuzzleQaKind::Question);
        $language = $this->gate->language($message->language, $author);
        $this->gate->noOpenQuestion($message->playerId, $message->puzzleId);

        $this->puzzleQaEntryRepository->save(new PuzzleQaEntry(
            id: Uuid::fromString($message->entryId),
            kind: PuzzleQaKind::Question,
            puzzle: $this->puzzleRepository->get($message->puzzleId),
            player: $author,
            language: $language,
            content: $text->value,
            createdAt: $this->clock->now(),
        ));
    }
}
