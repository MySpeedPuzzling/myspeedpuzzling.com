<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\LiveVideoBan;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\BanFromLiveVideo;
use SpeedPuzzling\Web\Message\LeaveOnlineTable;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Stores the ban - of the participant and, when the row is a player's, of the player too (every participant row of
 * theirs in the event) - and takes them off every lounge table and knock (F3) through LeaveOnlineTable, under each
 * lounge's LoungeLock.
 *
 * @throws CompetitionParticipantNotFound a participant of another event
 */
#[AsMessageHandler]
readonly final class BanFromLiveVideoHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private PlayerRepository $playerRepository,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private OnlineTableRepository $onlineTableRepository,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(BanFromLiveVideo $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $participant = $this->competitionParticipantRepository->get($message->participantId);

        if ($participant->competition->id->equals($competition->id) === false) {
            throw new CompetitionParticipantNotFound();
        }

        $this->liveVideoBanRepository->save(new LiveVideoBan(
            id: Uuid::fromString($message->banId),
            competition: $competition,
            participant: $participant,
            player: $participant->player,
            bannedBy: $message->bannedByPlayerId === null ? null : $this->playerRepository->get($message->bannedByPlayerId),
            bannedAt: $this->clock->now(),
            until: $message->until,
        ));

        // Off every lounge table and knock of theirs (F3), as a take-out (TakePersonOutOfVenueHandler): a seat would stay
        // listed - their video id among the table's voices - until their page stops beating. Every row of the same person
        // (the ban is of the player); the caller takes them out of every video room of the event, the tables' too
        $ids = array_map(
            static fn (CompetitionParticipant $row): string => strtolower($row->id->toString()),
            $this->competitionParticipantRepository->samePersonInCompetition($participant),
        );

        // Seats are written under their lounge's LoungeLock only (OnlineTableSeat): one LeaveOnlineTable per lounge day and
        // person they sit or knock in - it takes that lock (nested, the same transaction) and closes or counts down a table
        // left empty as any leave does
        $leaves = [];

        foreach ($this->onlineTableRepository->seatsOfParticipants($competition->id->toString(), $ids) as $seat) {
            if ($seat->participant !== null) {
                $leaves[$seat->table->scope . '|' . strtolower($seat->participant->id->toString())] = [$seat->table->scope, strtolower($seat->participant->id->toString())];
            }
        }

        // Always the same order: two bans at once take the lounges' locks one after the other, never crosswise
        ksort($leaves);

        foreach ($leaves as [$scope, $participantId]) {
            $this->messageBus->dispatch(new LeaveOnlineTable($competition->id->toString(), $scope, $participantId));
        }

        // A seat whose lounge day is no more (its rounds lost online timing or moved away - LeaveOnlineTable finds no day
        // and leaves it): nobody reads that lounge any more, so no lock guards anything there; deleted as is
        foreach ($this->onlineTableRepository->seatsOfParticipants($competition->id->toString(), $ids) as $seat) {
            $this->onlineTableRepository->deleteSeat($seat);
        }
    }
}
