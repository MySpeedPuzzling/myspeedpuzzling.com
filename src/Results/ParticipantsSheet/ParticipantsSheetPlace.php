<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * A person's place in a round (CompetitionParticipantRound) - in it alone, or in a pair/team of it (`teamId`). The
 * official fields (table number, result, qualified, entered by/at) belong to the place in a solo round only; in a
 * pair/team round they live on the team (ParticipantsSheetTeam) and are empty here.
 */
readonly final class ParticipantsSheetPlace implements \JsonSerializable
{
    public function __construct(
        public string $id,
        public string $participantId,
        public string $roundId,
        public null|string $teamId,
        public null|int $table,
        public RoundEntryResult $result,
        public bool $qualified,
        public null|DateTimeImmutable $enteredAt,
        // Who entered the result - a name, else "#CODE"
        public null|string $enteredBy,
        // A `pick` round's entry (competition toolkit A4): the JSON carries `puzzles` (null = nothing recorded); absent
        // on every other round
        public bool $puzzlesUsed = false,
        public null|RoundEntryPuzzles $puzzles = null,
        // Finished with pieces missing (competition toolkit T6) - the JSON carries `missingPieces` only when set
        public null|int $missingPieces = null,
        // An entry of a round that uses divisions (shared-puzzles-and-divisions.md §3.4): the JSON carries `division`
        // (the division id, null = none); absent on every other round
        public bool $divisionUsed = false,
        public null|string $division = null,
        // A result online timing recorded by itself (OnlineAutomaticResult): the JSON carries `enteredAutomatically: true`
        // only then - a typed same value makes it the organiser's (venue.md §4)
        public bool $enteredAutomatically = false,
    ) {
    }

    /**
     * @return array{id: string, participantId: string, roundId: string, teamId: null|string, table: null|int, result: null|array{seconds: int}|array{piecesPlaced: int}|array{didNotStart: true}, qualified: bool, enteredAt: null|string, enteredBy: null|string, puzzles?: null|list<array{roundPuzzleId: string, done: bool, atSeconds?: int, piecesPlaced?: int}>, missingPieces?: int, inExtraTime?: true, division?: null|string, enteredAutomatically?: true}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'participantId' => $this->participantId,
            'roundId' => $this->roundId,
            'teamId' => $this->teamId,
            'table' => $this->table,
            'result' => $this->result->toWire(),
            'qualified' => $this->qualified,
            'enteredAt' => $this->enteredAt?->format(DateTimeImmutable::ATOM),
            'enteredBy' => $this->enteredBy,
            ...($this->puzzlesUsed ? ['puzzles' => $this->puzzles?->toWire()] : []),
            ...($this->missingPieces !== null ? ['missingPieces' => $this->missingPieces] : []),
            // In extra time (extra-time.md) - the key only when marked
            ...($this->result->inExtraTime ? ['inExtraTime' => true] : []),
            ...($this->divisionUsed ? ['division' => $this->division] : []),
            ...($this->enteredAutomatically ? ['enteredAutomatically' => true] : []),
        ];
    }
}
