<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\AddLeaguePlanPuzzlesToNights;
use SpeedPuzzling\Web\Message\ArrangeRoundPuzzles;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\SetCompetitionRoundPuzzles;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanNight;
use SpeedPuzzling\Web\Services\Leagues\LeagueHomeAccess;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The nested messages run in this handler's transaction, so one refused puzzle or format rolls back every night. The
 * puzzles first, then "each team solves one" - the order the format rules need.
 */
#[AsMessageHandler]
readonly final class AddLeaguePlanPuzzlesToNightsHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private LeaguePuzzlePlanReader $leaguePuzzlePlanReader,
        private LeagueHomeAccess $leagueHomeAccess,
        private CompetitionRoundRepository $competitionRoundRepository,
        private SecretPuzzleHides $secretPuzzleHides,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueAccessDenied
     * @throws LeagueInputRefused
     */
    public function __invoke(AddLeaguePlanPuzzlesToNights $message): void
    {
        $plan = $this->leaguePuzzlePlanReader->read($message->leagueId, null);
        $wanted = [];

        foreach ($message->nights as $roundId => $competitionId) {
            $night = $plan->nights[strtolower((string) $roundId)] ?? null;

            // The round's own event is the one that was locked
            if ($night === null || $night->competitionId !== strtolower($competitionId)) {
                throw new LeagueInputRefused('nights', LeagueInputRefused::UNKNOWN);
            }

            $this->leagueHomeAccess->assertCanEditCompetition($message->actingPlayerId, $night->competitionId);

            // Made ready in the meantime: nothing to do
            if (isset($plan->nightsToPrepare[$night->roundId])) {
                $wanted[$night->roundId] = self::puzzlesOfNight($plan, $night);
            }
        }

        if ($wanted === []) {
            return;
        }

        // Every round and puzzle at once, before any night changes (the nested handlers take them again)
        $this->secretPuzzleHides->lockRoundsForChange(
            array_map(strval(...), array_keys($wanted)),
            array_values(array_unique(array_merge(...array_values($wanted)))),
        );

        foreach ($wanted as $roundId => $puzzleIds) {
            $roundId = (string) $roundId;
            $night = $plan->nights[$roundId];
            $round = $this->competitionRoundRepository->get($roundId);
            $onNight = array_map(static fn (CompetitionRoundPuzzle $row): string => $row->puzzle->id->toString(), array_values($round->roundPuzzles->toArray()));

            $this->messageBus->dispatch(new SetCompetitionRoundPuzzles($roundId, array_values(array_unique([...$onNight, ...$puzzleIds])), refuseToReveal: true));

            if ($night->isPickOne() === false) {
                $this->messageBus->dispatch(new EditCompetitionRound(
                    roundId: $roundId,
                    competitionId: $night->competitionId,
                    name: $round->name,
                    minutesLimit: $round->minutesLimit ?? 0,
                    startsAt: $round->startsAt,
                    timezone: $night->timezone,
                    badgeBackgroundColor: null,
                    badgeTextColor: null,
                    category: $round->category,
                    keepFields: EditCompetitionRound::FIELDS,
                    puzzleFormat: RoundPuzzleFormat::Pick,
                    puzzlesToSolve: 1,
                ));
            }

            // "A" on the plan is "A" on the night - a label the organiser gave a puzzle stays. Locked again to read the
            // rows just added (it clears the entity manager)
            $this->secretPuzzleHides->lockRoundsForChange([$roundId]);
            $rows = [];

            foreach ($this->competitionRoundRepository->get($roundId)->roundPuzzles as $row) {
                $rows[$row->puzzle->id->toString()] = $row->id->toString();
            }

            $this->messageBus->dispatch(new ArrangeRoundPuzzles(
                $roundId,
                $night->competitionId,
                array_values(array_filter(array_map(static fn (string $puzzleId): null|string => $rows[$puzzleId] ?? null, $puzzleIds))),
                [],
            ));
        }
    }

    /**
     * The whole set of every division that plays there, in letter order - a team swapping boxes on the evening then
     * finds the other one too - and whatever else is planned for the night.
     *
     * @return list<string>
     */
    private static function puzzlesOfNight(LeaguePuzzlePlan $plan, LeaguePuzzlePlanNight $night): array
    {
        $puzzleIds = [];

        foreach ($plan->teams as $team) {
            foreach ($team->cells as $cell) {
                if ($cell->roundId === $night->roundId) {
                    foreach (array_keys($plan->setOf($team)->puzzles) as $puzzleId) {
                        $puzzleIds[(string) $puzzleId] = (string) $puzzleId;
                    }
                }
            }
        }

        foreach ($plan->nightsToPrepare[$night->roundId] ?? [] as $puzzleId) {
            $puzzleIds[$puzzleId] = $puzzleId;
        }

        return array_values($puzzleIds);
    }
}
