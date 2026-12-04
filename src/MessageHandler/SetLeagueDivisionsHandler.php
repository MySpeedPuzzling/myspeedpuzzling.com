<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntrantLink;
use SpeedPuzzling\Web\Exceptions\LeagueDivisionsInUse;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantLinkRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use SpeedPuzzling\Web\Value\League\LeagueNamedItems;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SetLeagueDivisionsHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private LeagueEntrantLinkRepository $leagueEntrantLinkRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     * @throws LeagueDivisionsInUse
     *
     * @return list<string> the participants whose second team link was removed (one person, one team per division -
     *     teams of two cleared divisions now share "no division"), sorted
     */
    public function __invoke(SetLeagueDivisions $message): array
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $current = $this->leagueDivisionRepository->ofLeague($league);
        $plan = LeagueNamedItems::plan($current, $message->divisions, 'divisions', LeagueDivision::NAME_MAX_LENGTH, $league::MAX_DIVISIONS);

        $clearedEntrants = [];
        $removedWeekRounds = [];
        $inUseNames = [];

        foreach ($plan->removed as $division) {
            $entrants = $this->leagueEntrantRepository->ofDivision($division);
            $weekRounds = $this->leagueWeekRoundRepository->ofLeagueDivision($division);

            if ($entrants !== [] || $weekRounds !== []) {
                $inUseNames[] = $division->name;
            }

            array_push($clearedEntrants, ...$entrants);
            array_push($removedWeekRounds, ...$weekRounds);
        }

        $reason = LeagueDivisionsInUse::IN_USE;

        // The first division: the week rounds without one would count for nobody
        if ($current === [] && $plan->kept === [] && $message->divisions !== []) {
            foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
                if ($weekRound->leagueDivision === null) {
                    $removedWeekRounds[] = $weekRound;
                    $reason = LeagueDivisionsInUse::UNMAPPED_ROUNDS;
                }
            }
        }

        if (($clearedEntrants !== [] || $removedWeekRounds !== []) && $message->confirmClearing === false) {
            throw new LeagueDivisionsInUse($reason, $inUseNames, count($clearedEntrants), count($removedWeekRounds));
        }

        $doubleLinks = $this->doubleLinks($league, $clearedEntrants);

        foreach ($clearedEntrants as $entrant) {
            $entrant->placeIn(null, $entrant->group);
        }

        $unlinked = [];

        foreach ($doubleLinks as $link) {
            $unlinked[$link->participant->id->toString()] = true;
            $this->leagueEntrantLinkRepository->delete($link);
        }

        foreach ($removedWeekRounds as $weekRound) {
            $this->leagueWeekRoundRepository->delete($weekRound);
        }

        foreach ($plan->removed as $division) {
            $this->leagueDivisionRepository->delete($division);
        }

        foreach ($plan->items as $position => [$division, $name]) {
            if ($division === null) {
                $this->leagueDivisionRepository->save(new LeagueDivision(Uuid::uuid7(), $league, $name, $position + 1));
            } else {
                $division->change($name, $position + 1);
            }
        }

        $participantIds = array_map(strval(...), array_keys($unlinked));
        sort($participantIds);

        return $participantIds;
    }

    /**
     * The links that would give a person two teams without a division once the cleared teams lose theirs: per person,
     * a regular link before a substitute one, then the team already without a division, then the earliest division,
     * then by name stays; the others go - read before anything changes.
     *
     * @param list<LeagueEntrant> $clearedEntrants
     *
     * @return list<LeagueEntrantLink>
     */
    private function doubleLinks(League $league, array $clearedEntrants): array
    {
        if ($clearedEntrants === []) {
            return [];
        }

        $cleared = [];

        foreach ($clearedEntrants as $entrant) {
            $cleared[$entrant->id->toString()] = true;
        }

        $byParticipant = [];

        foreach ($this->leagueEntrantLinkRepository->ofLeague($league) as $link) {
            $entrant = $link->entrant;

            if ($link->kind !== LeagueLinkKind::Linked || $entrant->isRemoved()) {
                continue;
            }

            if (isset($cleared[$entrant->id->toString()]) || $entrant->division === null) {
                $byParticipant[$link->participant->id->toString()][] = $link;
            }
        }

        $gone = [];

        foreach ($byParticipant as $links) {
            if (count($links) < 2) {
                continue;
            }

            usort($links, static fn (LeagueEntrantLink $a, LeagueEntrantLink $b): int => [$a->substitute, $a->entrant->division->position ?? 0, $a->entrant->name, $a->entrant->id->toString()] <=> [$b->substitute, $b->entrant->division->position ?? 0, $b->entrant->name, $b->entrant->id->toString()]);
            array_push($gone, ...array_slice($links, 1));
        }

        return $gone;
    }
}
