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
use SpeedPuzzling\Web\Services\Leagues\LeagueEventDivisionMapping;
use SpeedPuzzling\Web\Services\Leagues\LeagueRounds;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use SpeedPuzzling\Web\Value\League\LeagueNamedItems;
use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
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
        private LeagueEventDivisionMapping $leagueEventDivisionMapping,
        private LeagueRounds $leagueRounds,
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

        if ($removedWeekRounds !== []) {
            // Before the question: a yes would not help a manager
            $all = $this->leagueWeekRoundRepository->ofLeague($league);
            $kept = [];

            foreach ($all as $weekRound) {
                if (in_array($weekRound, $removedWeekRounds, true) === false) {
                    $kept[$weekRound->round->id->toString()] = true;
                }
            }

            $this->leagueRounds->assertMayLeave($league, $all, $kept, $message->actingPlayerId);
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

        $divisions = [];

        foreach ($plan->items as $position => [$division, $name]) {
            // null = no mark; false = keep it (`??` would read null as "keep")
            $shortName = isset($message->divisions[$position]) ? $message->divisions[$position]->shortName : false;

            if ($division === null) {
                $division = new LeagueDivision(Uuid::uuid7(), $league, $name, $position + 1, $shortName === false ? null : $shortName);
                $this->leagueDivisionRepository->save($division);
            } else {
                $division->change($name, $position + 1);

                if ($shortName !== false) {
                    $division->changeShortName($shortName);
                }
            }

            $divisions[] = $division;
        }

        // A new or renamed division takes the event divisions of the same name (moving-divisions.md Part 1); those of a
        // removed one go with it
        $this->leagueEventDivisionMapping->fill(
            $league,
            $divisions,
            removedDivisionIds: array_fill_keys(array_map(static fn (LeagueDivision $division): string => $division->id->toString(), $plan->removed), true),
        );

        // Points of a removed division go with it; with one division left there is nothing to score per division
        // (moving-divisions.md Part 2)
        $rules = $league->rules();

        if ($rules->divisionScoring !== []) {
            $left = count($divisions) >= 2 ? array_flip(array_map(static fn (LeagueDivision $division): string => strtolower($division->id->toString()), $divisions)) : [];
            $kept = array_intersect_key($rules->divisionScoring, $left);

            if ($kept !== $rules->divisionScoring) {
                $league->changeRules($rules->withDivisionScoring($kept));
            }
        }

        // Points by the place in the whole round (Part 7) are a choice between divisions, too
        if (count($divisions) < 2 && $rules->pointsFrom !== LeaguePointsFrom::Division) {
            $league->changeRules($league->rules()->withPointsFrom(LeaguePointsFrom::Division));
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
