<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingPerson;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Entity\LeagueRankingSharedName;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\GetRankingEvidence;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEvidence;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;

/**
 * Gives the lines of a ranking to its people by RankingWhoIsWho - the one write path of it (a round counted again, a file
 * imported, an answer of the organiser). A line keeps its person until its own name or account changes, so nothing
 * joined earlier falls apart by itself; a line that waits is asked about again every time.
 */
readonly final class RankingPeople
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private GetRankingEvidence $getRankingEvidence,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<LeagueRankingPoint> $lines every line of the ranking as it is to be, new ones included
     * @param array<string, true> $renamed ids of lines whose name changed since their person was found
     * @param list<string> $oneAgain names (keys) that stopped being shared - two people became one
     * @param array<string, LeagueRankingPerson> $answers scope => person, the organiser's answers given just now
     *
     * @return bool whether a line moved
     */
    public function settle(League $league, array $lines, array $renamed = [], array $oneAgain = [], array $answers = []): bool
    {
        $people = $this->repository->people($league);

        // Also those made just now - not in the database yet
        foreach ($lines as $line) {
            if ($line->person !== null) {
                $people[$line->person->id->toString()] ??= $line->person;
            }
        }

        $sharedNames = $this->repository->sharedNames($league);
        $evidence = $this->evidence($lines);

        foreach ($oneAgain as $nameKey) {
            if (isset($sharedNames[$nameKey])) {
                $this->repository->delete($sharedNames[$nameKey]);
                unset($sharedNames[$nameKey]);
            }
        }

        $whoIsWho = new RankingWhoIsWho(
            array_fill_keys(array_map(strval(...), array_keys($sharedNames)), true),
            [
                ...array_map(static fn ($decision): string => $decision->person->id->toString(), $this->repository->decisions($league)),
                ...array_map(static fn (LeagueRankingPerson $person): string => $person->id->toString(), $answers),
            ],
        );

        foreach ($people as $personId => $person) {
            $whoIsWho->addPerson($personId, $person->player?->id->toString());
        }

        foreach ($lines as $line) {
            $whoIsWho->see($evidence[$line->id->toString()]);
        }

        $open = [];

        foreach ($lines as $line) {
            $known = $evidence[$line->id->toString()];

            if ($line->person === null || $this->asksAgain($line, $known, $whoIsWho, isset($renamed[$line->id->toString()]))) {
                $open[] = $line;

                continue;
            }

            $personId = $line->person->id->toString();
            $whoIsWho->belongs($personId, $known);

            // Their account came later, on a line that is theirs already
            if ($known->playerId !== null && $line->person->player === null) {
                $line->person->linkAccount($this->repository->reference(Player::class, $known->playerId));
            }
        }

        $moved = false;

        $questions = [];

        foreach ($open as $key => $line) {
            $questions[$key] = $evidence[$line->id->toString()];
        }

        foreach (RankingWhoIsWho::inOrder($questions) as $key => $known) {
            $line = $open[$key];
            $who = $whoIsWho->of($known);
            $before = [$line->person, $line->waitsBecause];

            if ($who->wait !== null) {
                $line->waits($who->wait, $who->likelyPersonId !== null ? $people[$who->likelyPersonId] ?? null : null);
                $moved = $moved || $before !== [null, $who->wait];

                continue;
            }

            $person = $who->personId !== null ? $people[$who->personId] : $this->newPerson($league, $line);
            $people[$person->id->toString()] = $person;

            if ($known->playerId !== null && $person->player === null) {
                $person->linkAccount($this->repository->reference(Player::class, $known->playerId));
            }

            $line->belongsTo($person, $who->match ?? RankingMatch::First);
            $whoIsWho->belongs($person->id->toString(), $known);
            $moved = $moved || $before[0] !== $person;
        }

        foreach ($whoIsWho->newlyShared() as $nameKey) {
            $this->repository->save(new LeagueRankingSharedName(Uuid::uuid7(), $league, $nameKey));
        }

        $this->dropAccountsNobodyCarries($people, $lines, $evidence);
        $this->nameByNewestLine($lines);
        $this->forgetEmptyPeople($people, $lines, $league);

        return $moved;
    }

    /**
     * @param list<LeagueRankingPoint> $lines
     *
     * @return array<string, RankingEvidence> line id => evidence
     */
    public function evidence(array $lines): array
    {
        $entries = [];

        foreach ($lines as $line) {
            if ($line->entry !== null) {
                $entries[] = $line->entry->id->toString();
            }
        }

        $ofEntries = $this->getRankingEvidence->ofEntries($entries);
        $evidence = [];

        foreach ($lines as $line) {
            $evidence[$line->id->toString()] = $line->entry !== null && isset($ofEntries[$line->entry->id->toString()])
                ? $ofEntries[$line->entry->id->toString()]
                : new RankingEvidence(
                    key: $line->id->toString(),
                    scope: $line->importScope ?? $line->id->toString(),
                    name: $line->name,
                    nameKey: $line->nameKey,
                    eventKey: RankingImportedLine::eventKeyOf((string) $line->eventName, $line->day->format('Y-m-d')),
                    playerId: $line->importedPlayer?->id->toString(),
                    country: $line->country,
                    day: $line->day->format('Y-m-d'),
                );
        }

        return $evidence;
    }

    private function asksAgain(LeagueRankingPoint $line, RankingEvidence $known, RankingWhoIsWho $whoIsWho, bool $renamed): bool
    {
        if ($line->person === null) {
            return true;
        }

        $personsPlayer = $line->person->player?->id->toString();

        if ($known->playerId !== null && $known->playerId !== $personsPlayer) {
            // Another account than the person's, or somebody else here has it already
            return $personsPlayer !== null || $whoIsWho->personOfAccount($known->playerId) !== null;
        }

        // The participant was disconnected from the account that brought the line here
        if ($known->playerId === null && $line->matchedBy === RankingMatch::Account && $line->person->accountByOrganiser === false) {
            return true;
        }

        return $renamed && $line->matchedBy !== RankingMatch::Account && $line->matchedBy !== RankingMatch::Organiser;
    }

    private function newPerson(League $league, LeagueRankingPoint $line): LeagueRankingPerson
    {
        $person = new LeagueRankingPerson(Uuid::uuid7(), $league, $line->name, $this->clock->now());
        $this->repository->save($person);

        return $person;
    }

    /**
     * @param array<string, LeagueRankingPerson> $people
     * @param list<LeagueRankingPoint> $lines
     * @param array<string, RankingEvidence> $evidence
     */
    private function dropAccountsNobodyCarries(array $people, array $lines, array $evidence): void
    {
        $carried = [];

        foreach ($lines as $line) {
            $playerId = $evidence[$line->id->toString()]->playerId;

            if ($line->person !== null && $playerId !== null) {
                $carried[$line->person->id->toString()] = true;
            }
        }

        foreach ($people as $personId => $person) {
            if ($person->player !== null && $person->accountByOrganiser === false && !isset($carried[$personId])) {
                $person->unlinkAccount();
            }
        }
    }

    /**
     * The organiser's newest spelling - of an event on the site before one of a file.
     *
     * @param list<LeagueRankingPoint> $lines
     */
    private function nameByNewestLine(array $lines): void
    {
        $newest = [];

        foreach ($lines as $line) {
            if ($line->person === null) {
                continue;
            }

            $key = $line->person->id->toString();
            $current = $newest[$key] ?? null;

            if ($current === null || [$line->entry !== null, $line->day, $line->id->toString()] > [$current->entry !== null, $current->day, $current->id->toString()]) {
                $newest[$key] = $line;
            }
        }

        foreach ($newest as $line) {
            $line->person?->rename($line->name);
        }
    }

    /**
     * Nobody is kept without a line - but for somebody the organiser decided about: the answer holds when the line is back.
     *
     * @param array<string, LeagueRankingPerson> $people
     * @param list<LeagueRankingPoint> $lines
     */
    private function forgetEmptyPeople(array $people, array $lines, League $league): void
    {
        $keep = [];

        foreach ($lines as $line) {
            foreach ([$line->person, $line->likelyPerson] as $person) {
                if ($person !== null) {
                    $keep[$person->id->toString()] = true;
                }
            }
        }

        foreach ($this->repository->decisions($league) as $decision) {
            $keep[$decision->person->id->toString()] = true;
        }

        foreach ($people as $personId => $person) {
            if (!isset($keep[$personId]) && $person->shownName === null) {
                $this->repository->delete($person);
            }
        }
    }
}
