<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\SetCompetitionRoundPuzzles;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPuzzles;
use SpeedPuzzling\Web\Repository\CompetitionRoundPuzzleRepository;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every nested message runs in this handler's transaction (each in its own savepoint): a refused puzzle or format rolls
 * back every night. The order per night is the one the format rules need: back to one result before puzzles are taken
 * away (a pick round never holds fewer puzzles than its entries pick), pick 1 only once the pool is there.
 */
#[AsMessageHandler]
readonly final class SetUpLeagueWizardPuzzlesHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private CompetitionRoundPuzzleRepository $competitionRoundPuzzleRepository,
    ) {
    }

    public function __invoke(SetUpLeagueWizardPuzzles $message): void
    {
        // A new puzzle is created once, with its first night - the others take it by its id
        $newPuzzleIds = [];

        foreach ($message->newPuzzles as $key => $add) {
            $this->messageBus->dispatch($add);
            $newPuzzleIds[$key] = $this->competitionRoundPuzzleRepository->get($add->roundPuzzleId->toString())->puzzle->id->toString();
        }

        foreach ($message->rounds as $round) {
            $puzzleIds = array_values(array_unique([
                ...$round->catalogueIds,
                ...array_map(static fn (string $key): string => $newPuzzleIds[$key], $round->newPuzzleKeys),
            ]));

            $format = $round->format;
            // To "solve all": format first (a pick round of 1 refuses a second puzzle); to "pick 1": puzzles first
            $formatFirst = $format?->puzzleFormat === RoundPuzzleFormat::Total;

            if ($format !== null && $formatFirst) {
                $this->messageBus->dispatch($format);
            }

            $this->messageBus->dispatch(new SetCompetitionRoundPuzzles($round->roundId, $puzzleIds, refuseToReveal: true));

            if ($format !== null && $formatFirst === false) {
                $this->messageBus->dispatch($format);
            }
        }
    }
}
