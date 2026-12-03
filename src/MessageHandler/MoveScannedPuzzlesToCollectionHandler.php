<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\MovePuzzlesToCollection;
use SpeedPuzzling\Web\Message\MoveScannedPuzzlesToCollection;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Groups the puzzles by the collection they leave and moves each group the way a collection page moves its selection
 * (MovePuzzlesToCollectionHandler) - inside this one handler, so the whole batch is one transaction.
 */
#[AsMessageHandler]
readonly final class MoveScannedPuzzlesToCollectionHandler
{
    public function __construct(
        private MovePuzzlesToCollectionHandler $movePuzzlesToCollection,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(MoveScannedPuzzlesToCollection $message): SelectedPuzzlesOutcome
    {
        /** @var array<string, array{source: null|string, puzzleIds: list<string>}> $groups */
        $groups = [];

        foreach ($message->sourceCollectionIds as $puzzleId => $sourceCollectionId) {
            $key = $sourceCollectionId ?? '';
            $groups[$key] ??= ['source' => $sourceCollectionId, 'puzzleIds' => []];
            $groups[$key]['puzzleIds'][] = (string) $puzzleId;
        }

        $changed = 0;
        $alreadyThere = 0;
        $skipped = 0;

        foreach ($groups as $group) {
            $outcome = ($this->movePuzzlesToCollection)(new MovePuzzlesToCollection(
                $message->playerId,
                $group['puzzleIds'],
                $group['source'],
                $message->targetCollectionId,
            ));

            $changed += $outcome->changed;
            $alreadyThere += $outcome->alreadyThere;
            $skipped += $outcome->skipped;
        }

        return new SelectedPuzzlesOutcome($changed, $alreadyThere, $skipped);
    }
}
