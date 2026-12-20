<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\LiveVideoBan;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\BanFromLiveVideo;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stores the ban - of the participant and, when the row is a player's, of the player too (every participant row of
 * theirs in the event) - and deletes their lounge table seats and knocks (F3), as a take-out does.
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

        foreach ($this->onlineTableRepository->seatsOfParticipants($competition->id->toString(), $ids) as $seat) {
            $this->onlineTableRepository->deleteSeat($seat);
        }
    }
}
