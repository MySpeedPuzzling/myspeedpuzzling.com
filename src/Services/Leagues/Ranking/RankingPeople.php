<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingDecision;
use SpeedPuzzling\Web\Entity\LeagueRankingEventPair;
use SpeedPuzzling\Web\Entity\LeagueRankingPerson;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Entity\LeagueRankingSharedName;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPairFound;
use SpeedPuzzling\Web\Results\League\Ranking\RankingSettled;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEvidence;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;
use SpeedPuzzling\Web\Value\League\Ranking\RankingPairAnswer;

/**
 * The one write path of "whose line is it?" (a round counted again, a file imported, an answer of the organiser):
 * RankingSettlement decides, this writes it down - and then which lines are one event from two sources (RankingDoubles).
 *
 * Doctrine inserts before it deletes, so a row that only seems to go and come again is kept (a shared name), and an account
 * never moves from one person to another in one flush - the settlement gives a line with it to whoever has it.
 */
readonly final class RankingPeople
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingKnownLines $knownLines,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<LeagueRankingPoint> $lines every line of the ranking as it is to be, new ones included
     * @param array<string, true> $renamed ids of lines whose name changed since their person was found
     * @param array<string, string> $moved ids of lines whose event or day changed => the event they were of
     * @param list<string> $oneAgain names (keys) that stopped being shared - two people became one
     * @param array<string, LeagueRankingPerson> $answers scope => person, the organiser's answers given just now
     *
     * @return bool whether a line moved, or another one counts now
     */
    public function settle(League $league, array $lines, array $renamed = [], array $moved = [], array $oneAgain = [], array $answers = []): bool
    {
        $people = $this->repository->people($league);

        // Also those made just now - not in the database yet
        foreach ($lines as $line) {
            if ($line->person !== null) {
                $people[$line->person->id->toString()] ??= $line->person;
            }
        }

        $sharedNames = $this->repository->sharedNames($league);
        $decisions = $this->repository->decisions($league);
        $evidence = $this->knownLines->evidence($lines);
        $settled = RankingSettlement::of(
            $this->knownLines->people($people),
            $this->knownLines->known($lines, $evidence, $renamed, $moved),
            array_diff_key(array_fill_keys(array_map(strval(...), array_keys($sharedNames)), true), array_flip($oneAgain)),
            [
                ...array_map(static fn (LeagueRankingDecision $decision): string => $decision->person->id->toString(), $decisions),
                ...array_map(static fn (LeagueRankingPerson $person): string => $person->id->toString(), $answers),
            ],
        );
        $changed = $this->write($league, $lines, $people, $settled);

        foreach ($decisions as $decision) {
            $isNow = $settled->isNow[$decision->person->id->toString()] ?? null;

            if ($isNow !== null && isset($people[$isNow])) {
                $decision->meansNow($people[$isNow]);
            }
        }

        foreach ($oneAgain as $nameKey) {
            if (isset($sharedNames[$nameKey]) && !in_array($nameKey, $settled->newlyShared, true)) {
                $this->repository->delete($sharedNames[$nameKey]);
            }
        }

        foreach ($settled->newlyShared as $nameKey) {
            if (!isset($sharedNames[$nameKey])) {
                $this->repository->save(new LeagueRankingSharedName(Uuid::uuid7(), $league, $nameKey));
            }
        }

        $this->dropAccountsNobodyCarries($people, $lines, $evidence);
        $this->nameByNewestLine($lines, $evidence);
        $this->forgetEmptyPeople($people, $lines, $league, $answers);

        return $this->countOnce($league, $lines, $evidence, $moved) || $changed;
    }

    /**
     * @param list<LeagueRankingPoint> $lines
     * @param array<string, LeagueRankingPerson> $people new ones are added
     */
    private function write(League $league, array $lines, array &$people, RankingSettled $settled): bool
    {
        $byId = [];

        foreach ($lines as $line) {
            $byId[$line->id->toString()] = $line;
        }

        foreach ($settled->newPeople as $personId => $lineId) {
            $people[$personId] = new LeagueRankingPerson(Uuid::uuid7(), $league, $byId[$lineId]->name, $this->clock->now());
            $this->repository->save($people[$personId]);
        }

        $accounts = [];

        foreach ($people as $personId => $person) {
            if ($person->player !== null) {
                $accounts[$person->player->id->toString()] = $personId;
            }
        }

        foreach ($settled->accounts as $personId => $playerId) {
            if ($people[$personId]->player === null && !isset($accounts[$playerId])) {
                $people[$personId]->linkAccount($this->repository->reference(Player::class, $playerId));
                $accounts[$playerId] = $personId;
            }
        }

        $moved = false;

        foreach ($settled->who as $lineId => $who) {
            $line = $byId[$lineId];
            $before = [$line->person, $line->waitsBecause];

            if ($who->wait !== null) {
                $line->waits($who->wait, $who->likelyPersonId !== null ? $people[$who->likelyPersonId] ?? null : null);
                $moved = $moved || $before !== [null, $who->wait];
            } else {
                $line->belongsTo($people[$settled->personIds[$lineId]], $who->match ?? RankingMatch::First);
                $moved = $moved || $before[0] !== $line->person;
            }
        }

        foreach ($settled->personIds as $lineId => $personId) {
            $maybe = isset($settled->maybe[$lineId]) ? $people[$settled->maybe[$lineId]] ?? null : null;

            if ($byId[$lineId]->likelyPerson !== $maybe) {
                $byId[$lineId]->maybeAlso($maybe);
            }
        }

        return $moved;
    }

    /**
     * @param list<LeagueRankingPoint> $lines
     * @param array<string, RankingEvidence> $evidence
     * @param array<string, string> $moved line id => the event it was of
     */
    private function countOnce(League $league, array $lines, array $evidence, array $moved = []): bool
    {
        $pairs = $this->repository->eventPairs($league);

        // An event whose name or day the organiser put right keeps the answers about it
        $eventNow = [];

        foreach ($lines as $line) {
            $was = $moved[$line->id->toString()] ?? null;

            if ($was !== null && $line->import !== null && $was !== $line->importedEventKey()) {
                $eventNow[$was] = $line->importedEventKey();
            }
        }

        $answers = array_filter(array_map(static fn (LeagueRankingEventPair $pair): null|RankingPairAnswer => $pair->answer, $pairs));
        $carried = [];

        foreach ($pairs as $key => $pair) {
            $brought = $eventNow[$pair->broughtKey] ?? $pair->broughtKey;
            $other = $eventNow[$pair->otherKey] ?? $pair->otherKey;

            if ($pair->answer !== null && RankingPairFound::keyOf($brought, $other) !== $key) {
                // Of two lists either may be the one brought now
                foreach ([RankingPairFound::keyOf($brought, $other), RankingPairFound::keyOf($other, $brought)] as $now) {
                    $answers[$now] ??= $pair->answer;
                    $carried[$key][] = $now;
                }
            }
        }

        $found = RankingDoubles::of($this->knownLines->sources($lines, $evidence), $answers);
        $changed = false;

        foreach ($carried as $key => $keys) {
            foreach ($keys as $now) {
                if (isset($found->pairs[$now]) && !isset($pairs[$now]) && $pairs[$key]->answer !== null) {
                    $pair = LeagueRankingEventPair::found(Uuid::uuid7(), $league, $found->pairs[$now]);
                    $pair->answered($pairs[$key]->answer);
                    $this->repository->save($pair);
                    $this->repository->delete($pairs[$key]);
                    unset($pairs[$key]);
                    $pairs[$now] = $pair;
                    $changed = true;

                    break;
                }
            }
        }

        foreach ($lines as $line) {
            [$key, $rank] = $found->doubles[$line->id->toString()] ?? [null, 0];
            $changed = $line->isDouble($key, $rank) || $changed;
        }

        foreach ($pairs as $key => $pair) {
            if (isset($found->pairs[$key])) {
                $pair->foundAgain($found->pairs[$key]);
            } elseif ($pair->answer !== null) {
                $pair->gone();
            } else {
                $this->repository->delete($pair);
            }
        }

        foreach (array_diff_key($found->pairs, $pairs) as $pair) {
            $this->repository->save(LeagueRankingEventPair::found(Uuid::uuid7(), $league, $pair));
            $changed = true;
        }

        return $changed;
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
            if ($line->person !== null && ($evidence[$line->id->toString()]->playerId ?? null) !== null) {
                $carried[$line->person->id->toString()] = true;
            }
        }

        foreach ($people as $person) {
            if ($person->player !== null && $person->accountByOrganiser === false && !isset($carried[$person->id->toString()])) {
                $person->unlinkAccount();
            }
        }
    }

    /**
     * The names again after a list's names were shown or hidden: the public table reads the person's name.
     */
    public function nameAgain(League $league): void
    {
        $lines = $this->repository->points($league);
        $this->nameByNewestLine($lines, $this->knownLines->evidence($lines));
    }

    /**
     * The organiser's newest spelling - of an event on the site before one of a file. Only a spelling everybody may see
     * names somebody who is on the public page: published results or a list whose names may be shown; a list kept to the
     * organisers names only those who have nothing else (and are not public).
     *
     * @param list<LeagueRankingPoint> $lines
     * @param array<string, RankingEvidence> $evidence
     */
    private function nameByNewestLine(array $lines, array $evidence): void
    {
        $newest = [];

        foreach ($lines as $line) {
            if ($line->person === null || !isset($evidence[$line->id->toString()])) {
                continue;
            }

            $key = $line->person->id->toString();
            $current = $newest[$key] ?? null;

            if ($current === null || [self::isPublic($line), $line->entry !== null, $line->day, $line->id->toString()] > [self::isPublic($current), $current->entry !== null, $current->day, $current->id->toString()]) {
                $newest[$key] = $line;
            }
        }

        foreach ($newest as $line) {
            $line->person?->rename($line->name);
        }
    }

    private static function isPublic(LeagueRankingPoint $line): bool
    {
        return $line->entry !== null || $line->import?->namesPublicAt !== null;
    }

    /**
     * Nobody is kept without a line - but for somebody the organiser decided about: the answer holds when the line is back.
     *
     * @param array<string, LeagueRankingPerson> $people
     * @param list<LeagueRankingPoint> $lines
     * @param array<string, LeagueRankingPerson> $answers
     */
    private function forgetEmptyPeople(array $people, array $lines, League $league, array $answers): void
    {
        $keep = [];

        foreach ($lines as $line) {
            foreach ([$line->person, $line->likelyPerson] as $person) {
                if ($person !== null) {
                    $keep[$person->id->toString()] = true;
                }
            }
        }

        foreach ([...array_values(array_map(static fn (LeagueRankingDecision $decision): LeagueRankingPerson => $decision->person, $this->repository->decisions($league))), ...array_values($answers)] as $person) {
            $keep[$person->id->toString()] = true;
        }

        foreach ($people as $person) {
            if (!isset($keep[$person->id->toString()])) {
                $this->repository->delete($person);
            }
        }
    }
}
