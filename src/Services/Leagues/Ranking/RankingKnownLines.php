<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Entity\LeagueRankingPerson;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Query\GetRankingEvidence;
use SpeedPuzzling\Web\Results\League\Ranking\RankingSourceLine;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEvidence;
use SpeedPuzzling\Web\Value\League\Ranking\RankingKnownLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingKnownPerson;

/**
 * The stored lines and people of a ranking as the pure parts read them (RankingSettlement, RankingDoubles).
 */
readonly final class RankingKnownLines
{
    public function __construct(
        private GetRankingEvidence $getRankingEvidence,
    ) {
    }

    /**
     * @param list<LeagueRankingPoint> $lines
     *
     * @return array<string, RankingEvidence> line id => evidence; a line whose participant was removed has none - it says
     *     nothing about anybody any more and goes when its round is counted
     */
    public function evidence(array $lines): array
    {
        $rounds = [];

        foreach ($lines as $line) {
            if ($line->round !== null) {
                $rounds[$line->round->id->toString()] = true;
            }
        }

        $ofEntries = $this->getRankingEvidence->ofRounds(array_map(strval(...), array_keys($rounds)));
        $evidence = [];

        foreach ($lines as $line) {
            $known = $line->entry !== null ? $ofEntries[$line->entry->id->toString()] ?? null : self::ofList($line);

            if ($known !== null) {
                $evidence[$line->id->toString()] = $known;
            }
        }

        return $evidence;
    }

    /**
     * @param array<string, LeagueRankingPerson> $people
     *
     * @return array<string, RankingKnownPerson>
     */
    public function people(array $people): array
    {
        return array_map(static fn (LeagueRankingPerson $person): RankingKnownPerson => new RankingKnownPerson(ParticipantNameKey::of($person->name), $person->player?->id->toString(), $person->accountByOrganiser), $people);
    }

    /**
     * @param list<LeagueRankingPoint> $lines
     * @param array<string, RankingEvidence> $evidence
     * @param array<string, true> $renamed line ids
     * @param array<string, string> $moved line id => the event it was of
     *
     * @return array<string, RankingKnownLine> line id => line
     */
    public function known(array $lines, array $evidence, array $renamed = [], array $moved = []): array
    {
        $known = [];

        foreach ($lines as $line) {
            $id = $line->id->toString();

            if (isset($evidence[$id])) {
                $known[$id] = new RankingKnownLine($evidence[$id], $line->person?->id->toString(), $line->matchedBy, isset($renamed[$id]), isset($moved[$id]), $line->person !== null ? $line->likelyPerson?->id->toString() : null);
            }
        }

        return $known;
    }

    /**
     * @param list<LeagueRankingPoint> $lines
     * @param array<string, RankingEvidence> $evidence
     *
     * @return array<string, RankingSourceLine> line id => line, of people only
     */
    public function sources(array $lines, array $evidence): array
    {
        $sources = [];

        foreach ($lines as $line) {
            $known = $evidence[$line->id->toString()] ?? null;

            if ($line->person !== null && $known !== null) {
                $sources[$line->id->toString()] = new RankingSourceLine($line->person->id->toString(), $known->eventKey, $known->eventName, $line->day->format('Y-m-d'), $line->import?->id->toString(), self::listOrder($line));
            }
        }

        return $sources;
    }

    /**
     * The newer list is the greater one - by when it was first brought (its id is a UUIDv7 made then), so an old list
     * brought again in place of itself does not become the newer one.
     */
    public static function listOrder(LeagueRankingPoint $line): string
    {
        return $line->import !== null ? $line->import->id->toString() : '';
    }

    private static function ofList(LeagueRankingPoint $line): RankingEvidence
    {
        return new RankingEvidence(
            key: $line->id->toString(),
            scope: $line->importScope ?? $line->id->toString(),
            name: $line->name,
            nameKey: $line->nameKey,
            eventKey: $line->importedEventKey(),
            playerId: $line->importedPlayer?->id->toString(),
            country: $line->country,
            day: $line->day->format('Y-m-d'),
            eventName: (string) $line->eventName,
        );
    }
}
