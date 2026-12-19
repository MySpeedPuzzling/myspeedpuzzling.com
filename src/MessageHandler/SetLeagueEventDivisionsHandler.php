<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueDivisionEventDivision;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\SetLeagueEventDivisions;
use SpeedPuzzling\Web\Repository\CompetitionDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueDivisionEventDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SetLeagueEventDivisionsHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private CompetitionDivisionRepository $competitionDivisionRepository,
        private LeagueDivisionEventDivisionRepository $leagueDivisionEventDivisionRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused an event division of no event of the league's nights, or a division of another league
     */
    public function __invoke(SetLeagueEventDivisions $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $events = [];

        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            $events[$weekRound->round->competition->id->toString()] = true;
        }

        $mappings = [];

        foreach ($this->leagueDivisionEventDivisionRepository->ofLeague($league) as $mapping) {
            $mappings[$mapping->competitionDivision->id->toString()] = $mapping;
        }

        // Everything is checked before anything changes
        $changes = [];

        foreach ($message->divisions as $eventDivisionId => $leagueDivisionId) {
            $eventDivision = $this->competitionDivisionRepository->find(strtolower((string) $eventDivisionId));

            if ($eventDivision === null || !isset($events[$eventDivision->competition->id->toString()])) {
                throw new LeagueInputRefused('divisions', LeagueInputRefused::UNKNOWN);
            }

            $division = $leagueDivisionId !== null
                ? $this->leagueDivisionRepository->findOfLeague($league, $leagueDivisionId) ?? throw new LeagueInputRefused('divisions', LeagueInputRefused::UNKNOWN)
                : null;
            $changes[] = [$eventDivision, $division];
        }

        foreach ($changes as [$eventDivision, $division]) {
            $mapping = $mappings[$eventDivision->id->toString()] ?? null;

            if ($division === null) {
                if ($mapping !== null) {
                    $this->leagueDivisionEventDivisionRepository->delete($mapping);
                }
            } elseif ($mapping !== null) {
                $mapping->mapTo($division);
            } else {
                $this->leagueDivisionEventDivisionRepository->save(new LeagueDivisionEventDivision(Uuid::uuid7(), $league, $division, $eventDivision, $this->clock->now()));
            }
        }
    }
}
