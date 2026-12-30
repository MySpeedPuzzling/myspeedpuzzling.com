<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use Closure;
use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RoundEntryLineUp;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * One round entry with its official record, for the organiser's tools (GetRoundResultEntries): a person of a solo
 * round (kind "person", CompetitionParticipantRound) or a pair/team (kind "team", CompetitionTeam) with its members.
 * `rank` is computed (OfficialResultsRanking), never stored - null for did not start and for no result yet.
 *
 * jsonSerialize() is the JSON shape every official results endpoint and Mercure update uses for an entry.
 */
readonly final class RoundResultEntry implements \JsonSerializable
{
    public const string KIND_PERSON = 'person';
    public const string KIND_TEAM = 'team';

    public function __construct(
        public RoundEntryRef $ref,
        /** self::KIND_PERSON | self::KIND_TEAM */
        public string $kind,
        public string $roundId,
        // Person: the participant's name; team: the team's name (null = unnamed)
        public null|string $name,
        // Person only
        public null|string $participantId,
        // Person: the participant's country; team: null (see $countries)
        public null|string $country,
        /** @var list<string> person: [country] when known; team: the members' countries, each once, in member order */
        public array $countries,
        /** @var list<RoundResultEntryMember> team members (active participants), empty for a person */
        public array $members,
        // Person: the linked MySpeedPuzzling player
        public null|string $playerId,
        public null|string $playerCode,
        public null|string $playerName,
        public null|int $tableNumber,
        public RoundEntryResult $result,
        public null|int $rank,
        public null|DateTimeImmutable $qualifiedAt,
        public null|DateTimeImmutable $resultEnteredAt,
        public null|string $resultEnteredById,
        public null|string $resultEnteredByName,
        // The result was recorded by the puzzler's own tap through online timing (OnlineAutomaticResult) - nobody at the
        // desk entered it; resultEnteredById/Name are null then
        public bool $resultEnteredAutomatically = false,
        // Person: the linked player's own private profile setting - never serialized, see forReferee()
        public bool $playerIsPrivate = false,
        // Person: forReferee() left the linked player out
        public bool $playerWithheld = false,
        // A `pick` round's entry (competition toolkit A3): its per-puzzle record - only serialized with $puzzlesUsed
        public null|RoundEntryPuzzles $puzzles = null,
        // The round is a `pick` round: the entry JSON carries `puzzles` (null = nothing recorded); absent otherwise
        public bool $puzzlesUsed = false,
        // A `pick` round's entry: the pieces it places when it finishes - its chosen puzzles once all K are recorded, else
        // the round's K biggest. The advancement seed's share of an unfinished result (AdvancementSeeding); never serialized
        public null|int $piecesCount = null,
        // A pair/team's line-up for the whole competition (CompetitionLineupId) - only while the competition has competitor
        // pages or a QR tag mode (competition toolkit R §1.8), so the judge's scanner resolves a line-up tag; else null
        public null|string $lineupId = null,
        // Finished with pieces missing (competition toolkit T6): how many - null = complete, or not finished
        public null|int $missingPieces = null,
        // The round uses divisions (shared-puzzles-and-divisions.md D2): the entry JSON carries `division` and
        // `divisionRank`; absent otherwise
        public bool $divisionsUsed = false,
        // The entry's division - null = none (it has the overall rank only)
        public null|RoundDivision $division = null,
        // The rank within its division (OfficialResultsRanking::rankWithin() - the overall rules inside the division)
        public null|int $divisionRank = null,
        // Who played a pair's/team's result (official-results.md "Who played") - null = everyone
        public null|RoundEntryLineUp $lineUp = null,
        // Solved offline, recorded with a camera and checked by a host (venue-parts.md §7): when that solve began
        public null|DateTimeImmutable $solvedOfflineAt = null,
    ) {
    }

    /**
     * The entry as a referee may see it (docs/features/competitions-management/live-results.md "Referees"): a linked
     * player who is private to the referee - PrivateProfileAccess semantics, `$isRevealed` = their allow list -
     * keeps the organiser's name only, without their #code, profile name or id. Organisers get every entry as it is.
     *
     * @param Closure(string): bool $isRevealed
     */
    public function forReferee(Closure $isRevealed): self
    {
        $hidePlayer = $this->playerId !== null && $this->playerIsPrivate && $isRevealed($this->playerId) === false;
        $members = array_map(static fn (RoundResultEntryMember $member): RoundResultEntryMember => $member->forReferee($isRevealed), $this->members);

        if ($hidePlayer === false && $members === $this->members) {
            return $this;
        }

        return new self(
            ref: $this->ref,
            kind: $this->kind,
            roundId: $this->roundId,
            name: $this->name,
            participantId: $this->participantId,
            country: $this->country,
            countries: $this->countries,
            members: $members,
            playerId: $hidePlayer ? null : $this->playerId,
            playerCode: $hidePlayer ? null : $this->playerCode,
            playerName: $hidePlayer ? null : $this->playerName,
            tableNumber: $this->tableNumber,
            result: $this->result,
            rank: $this->rank,
            qualifiedAt: $this->qualifiedAt,
            resultEnteredAt: $this->resultEnteredAt,
            resultEnteredById: $this->resultEnteredById,
            resultEnteredByName: $this->resultEnteredByName,
            resultEnteredAutomatically: $this->resultEnteredAutomatically,
            playerIsPrivate: $this->playerIsPrivate,
            playerWithheld: $hidePlayer,
            puzzles: $this->puzzles,
            puzzlesUsed: $this->puzzlesUsed,
            piecesCount: $this->piecesCount,
            lineupId: $this->lineupId,
            missingPieces: $this->missingPieces,
            divisionsUsed: $this->divisionsUsed,
            division: $this->division,
            divisionRank: $this->divisionRank,
            lineUp: $this->lineUp,
            solvedOfflineAt: $this->solvedOfflineAt,
        );
    }

    public function isQualified(): bool
    {
        return $this->qualifiedAt !== null;
    }

    /**
     * A name to show: the entry's name, else (an unnamed team) its members' names.
     */
    public function displayName(): string
    {
        if ($this->name !== null) {
            return $this->name;
        }

        return implode(', ', array_map(static fn (RoundResultEntryMember $member): string => $member->name, $this->members));
    }

    /**
     * Ids of the active participants the entry stands for - the person, or the team's members.
     *
     * @return list<string>
     */
    public function participantIds(): array
    {
        if ($this->participantId !== null) {
            return [$this->participantId];
        }

        return array_map(static fn (RoundResultEntryMember $member): string => $member->participantId, $this->members);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'ref' => $this->ref->toString(),
            'kind' => $this->kind,
            'id' => $this->ref->id,
            'roundId' => $this->roundId,
            'name' => $this->name,
            'displayName' => $this->displayName(),
            'participantId' => $this->participantId,
            'country' => $this->country,
            'countries' => $this->countries,
            'members' => $this->members,
            // Only on a team entry of a competition that uses competitor pages or QR tags - others keep their shape
            ...($this->lineupId !== null ? ['lineupId' => $this->lineupId] : []),
            'playerId' => $this->playerId,
            'playerCode' => $this->playerCode,
            'playerName' => $this->playerName,
            // Only on what a referee gets - the organisers' JSON stays as it was
            ...($this->playerWithheld ? ['playerWithheld' => true] : []),
            'tableNumber' => $this->tableNumber,
            'result' => $this->result->toWire(),
            // Only when a finished puzzle missed pieces (T6) - every other entry keeps its shape
            ...($this->missingPieces !== null ? ['missingPieces' => $this->missingPieces] : []),
            // Only when the result was in extra time (extra-time.md) - its own field, the result's wire format stays one key
            ...($this->result->inExtraTime ? ['inExtraTime' => true] : []),
            // Only when it was solved offline - every other entry keeps its shape
            ...($this->solvedOfflineAt !== null ? ['solvedOfflineAt' => $this->solvedOfflineAt->format(DateTimeImmutable::ATOM)] : []),
            // Only when a pair/team played with somebody missing or with a substitute - every other entry keeps its shape
            ...($this->lineUp !== null ? ['lineUp' => $this->lineUp->value] : []),
            // Only for an entry of a `pick` round - every other entry's JSON stays as it was (R-review-and-plan.md §1.8)
            ...($this->puzzlesUsed ? ['puzzles' => $this->puzzles?->toWire()] : []),
            'rank' => $this->rank,
            // Only for an entry of a round that uses divisions - every other entry's JSON stays as it was
            ...($this->divisionsUsed ? ['division' => $this->division, 'divisionRank' => $this->divisionRank] : []),
            'qualified' => $this->isQualified(),
            'qualifiedAt' => $this->qualifiedAt?->format(DateTimeImmutable::ATOM),
            'enteredAt' => $this->resultEnteredAt?->format(DateTimeImmutable::ATOM),
            'enteredBy' => $this->resultEnteredById === null ? null : [
                'playerId' => $this->resultEnteredById,
                'name' => $this->resultEnteredByName,
            ],
            // Only for a result online timing recorded by itself - every other entry's JSON stays as it was
            ...($this->resultEnteredAutomatically ? ['enteredAutomatically' => true] : []),
        ];
    }
}
