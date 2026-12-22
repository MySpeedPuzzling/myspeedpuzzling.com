<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineTable;
use SpeedPuzzling\Web\Entity\OnlineTableSeat;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * What every table write of a participant does first (venue-parts.md §4 "As built: F3"), under the lounge's lock:
 * the lounge's day, the person, and **who gets in** - LoungeAccess read fresh (`closed`, `taken_out`, `still_solving`) and
 * the read rule's window (a start a minute away counts as solving, LoungeAccess::stillSolvingAmong()). Nobody solving
 * sits at a table, knocks or answers there.
 */
final readonly class LoungeTableWrites
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRoundRepository $roundRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineTableRepository $onlineTableRepository,
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private LoungeTables $loungeTables,
        private GetUserBlocks $getUserBlocks,
    ) {
    }

    /**
     * @return array{LoungeDay, CompetitionParticipant}
     * @throws LoungeRefused
     */
    public function admit(string $competitionId, string $scope, string $roundId, string $participantId): array
    {
        $participant = $this->participantRepository->getOfCompetition($competitionId, $participantId);
        $round = $this->roundRepository->get($roundId);
        $day = $this->loungeDays->ofScope($competitionId, $scope) ?? throw new LoungeRefused('closed');
        $entered = $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $round->id->toString()) !== null;
        $refusal = $this->loungeAccess->refusalOf($day, $participant, $round, $entered, fresh: true);

        if ($refusal === null && $this->loungeAccess->stillSolvingAmong($day, [$participant->id->toString()]) !== []) {
            $refusal = 'still_solving';
        }

        if ($refusal !== null) {
            throw new LoungeRefused($refusal);
        }

        return [$day, $participant];
    }

    /**
     * The open table of this lounge as the read rule has it now
     *
     * @return array{table: OnlineTable, seats: list<OnlineTableSeat>, knocks: list<OnlineTableSeat>, visits: list<OnlineTableSeat>, stale: list<OnlineTableSeat>, closesAtMs: int, countdownFromMs: null|int}
     * @throws LoungeRefused `table_gone`
     */
    public function openTable(LoungeDay $day, string $tableId): array
    {
        $table = $this->onlineTableRepository->getOfScope($day->scope, $tableId);

        foreach ($this->loungeTables->of($day) as $open) {
            if ($open['table'] === $table) {
                return $open;
            }
        }

        throw new LoungeRefused('table_gone');
    }

    /**
     * Every seat (sitting or knocking) of the person in this lounge, except at `$keep` - deleted; a table left without
     * anybody who counts starts its 2 minutes
     *
     * @return list<string> the tables left
     */
    public function leaveOthers(LoungeDay $day, CompetitionParticipant $participant, null|OnlineTable $keep, \DateTimeImmutable $now): array
    {
        $left = [];

        foreach ($this->onlineTableRepository->seatsOfParticipants($day->competitionId, [$participant->id->toString()]) as $seat) {
            if ($seat->table->scope !== strtolower($day->scope) || $seat->table === $keep) {
                continue;
            }

            $left[$seat->table->id->toString()] = $seat->table;
            $this->onlineTableRepository->deleteSeat($seat);
        }

        if ($left === []) {
            return [];
        }

        foreach ($this->loungeTables->of($day) as $open) {
            if (!isset($left[$open['table']->id->toString()]) || !self::nobodyElse($open['seats'], $participant)) {
                continue;
            }

            // Its opener left within a minute and nobody else sits or knocks there: closed at once - opening and leaving
            // over and over makes no tables nobody sits at (the worker then forgets its video room)
            $others = array_values(array_filter(
                [...$open['seats'], ...$open['knocks']],
                static fn (OnlineTableSeat $seat): bool => $seat->participant === null || !$seat->participant->id->equals($participant->id),
            ));

            if (LoungeTables::closesAsItsOpenerLeaves($open['table'], $participant, $others, $now)) {
                $open['table']->close($now);

                continue;
            }

            $open['table']->becameEmpty($now);
        }

        // A table read closed meanwhile needs nothing more: it is due anyway
        return array_keys($left);
    }

    /**
     * Does somebody of these seats (a join: sitting or knocking - the venue hides the table over either; a let-in: sitting)
     * block this person, or is blocked by them (F3: at a table a block counts both ways, so the
     * two never sit together)? A join or knock is answered as at a closed table (`table_gone`: such a table is not
     * listed to them), a let-in as a knock that went - never anything that tells a block apart, nor who it is
     *
     * @param list<OnlineTableSeat> $seats
     */
    public function closedByABlock(array $seats, CompetitionParticipant $participant): bool
    {
        $playerId = $participant->player?->id->toString();

        if ($playerId === null) {
            return false;
        }

        $others = [];

        foreach ($seats as $seat) {
            $other = $seat->participant?->player?->id->toString();

            if ($other !== null && $other !== $playerId) {
                $others[] = $other;
            }
        }

        return $this->getUserBlocks->blockedEitherWay($playerId, array_values(array_unique($others))) !== [];
    }

    /**
     * @param list<OnlineTableSeat> $seats
     */
    public static function nobodyElse(array $seats, CompetitionParticipant $participant): bool
    {
        foreach ($seats as $seat) {
            if ($seat->participant !== null && !$seat->participant->id->equals($participant->id)) {
                return false;
            }
        }

        return true;
    }

    public static function seatOf(OnlineTable $table, CompetitionParticipant $participant, OnlineTableRepository $repository): null|OnlineTableSeat
    {
        foreach ($repository->seatsOf([$table->id->toString()]) as $seat) {
            if ($seat->participant !== null && $seat->participant->id->equals($participant->id)) {
                return $seat;
            }
        }

        return null;
    }
}
