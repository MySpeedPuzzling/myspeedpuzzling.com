<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Writes box decisions into the decision log with the whole box in `details`, so a deleted or changed one can be put
 * together again by hand. What is logged is what karma counts (docs/features/karma.md), so the moderator's is recalculated
 * here - the people who suggested the box, by the handlers that confirm and undo it.
 */
readonly final class PuzzleBoxDecisionLog
{
    public function __construct(
        private PuzzleModerationDecisionRecorder $recorder,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param list<string> $puzzleIds Every puzzle the decision is about
     * @param array<string, mixed> $details
     * @param null|string $note The reason of a declined suggestion
     */
    public function record(PuzzleModerationAction $action, Player $moderator, array $puzzleIds, array $details, null|string $note = null): void
    {
        $this->recorder->record(
            action: $action,
            decidedBy: $moderator,
            note: $note,
            details: ['puzzleIds' => $puzzleIds, ...$details],
        );
        $this->messageBus->dispatch(RecalculateKarma::forPlayers($moderator));
    }

    /**
     * @param list<PuzzleBoxItem> $items
     * @return array<string, mixed>
     */
    public static function snapshot(PuzzleBox $box, array $items): array
    {
        return [
            'boxId' => $box->id->toString(),
            'name' => $box->name,
            'nameLanguage' => $box->nameLanguage,
            'alternativeNames' => $box->alternativeNames ?? [],
            'ean' => $box->ean,
            'puzzlesCount' => $box->puzzlesCount,
            'image' => $box->image,
            'places' => array_map(static fn (PuzzleBoxItem $item): array => [
                'puzzleId' => $item->puzzle->id->toString(),
                'puzzleName' => $item->puzzle->name,
                'label' => $item->label,
                'wholeAsOne' => $item->wholeAsOne,
            ], $items),
        ];
    }

    /**
     * @param array<Puzzle> $puzzles
     * @return list<string>
     */
    public static function idsOf(array $puzzles): array
    {
        return array_values(array_unique(array_map(static fn (Puzzle $puzzle): string => $puzzle->id->toString(), $puzzles)));
    }
}
