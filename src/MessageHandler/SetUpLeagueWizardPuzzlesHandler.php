<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundPuzzleNotFound;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\SetCompetitionRoundPuzzles;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPuzzles;
use SpeedPuzzling\Web\Repository\CompetitionRoundPuzzleRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use SpeedPuzzling\Web\Value\League\LeagueWizardRoundPuzzles;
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
        private SecretPuzzleHides $secretPuzzleHides,
    ) {
    }

    public function __invoke(SetUpLeagueWizardPuzzles $message): void
    {
        $roundIds = array_map(static fn (LeagueWizardRoundPuzzles $round): string => $round->roundId, $message->rounds);

        // Every night's round and every listed puzzle row-locked at once, before any night is changed - the nested
        // handlers lock them again (the same transaction holds them already), so a night's own page adding one of these
        // puzzles meanwhile waits instead of deadlocking against the next night
        $this->secretPuzzleHides->lockRoundsForChange(
            $roundIds,
            array_values(array_unique(array_merge(...array_map(static fn (LeagueWizardRoundPuzzles $round): array => $round->catalogueIds, $message->rounds)))),
        );

        // A new puzzle is created once, with its first night - the others take it by its id. Sent again (the back
        // button, a double click), the page carries the same id: the puzzle made then is used, never a second one
        $newPuzzleIds = [];

        foreach ($message->newPuzzles as $key => $add) {
            $made = $this->madeBefore($add, $roundIds);

            if ($made !== null) {
                $newPuzzleIds[$key] = $made;

                continue;
            }

            try {
                $this->competitionRoundPuzzleRepository->get($add->roundPuzzleId->toString());
                // The id names a row of another round: never that row's puzzle - a puzzle of its own
                $add = new AddPuzzleToCompetitionRound(Uuid::uuid7(), $add->roundId, $add->userId, $add->brand, $add->puzzle, $add->piecesCount, null, $add->eans, $add->brandCodes, false);
            } catch (CompetitionRoundPuzzleNotFound) {
            }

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

    /**
     * The puzzle a first send of this page made, when the row is still on one of these nights
     *
     * @param list<string> $roundIds
     */
    private function madeBefore(AddPuzzleToCompetitionRound $add, array $roundIds): null|string
    {
        try {
            $row = $this->competitionRoundPuzzleRepository->get($add->roundPuzzleId->toString());
        } catch (CompetitionRoundPuzzleNotFound) {
            return null;
        }

        return in_array(strtolower($row->round->id->toString()), array_map(strtolower(...), $roundIds), true)
            ? $row->puzzle->id->toString()
            : null;
    }
}
