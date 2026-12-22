<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\LiveVideoBan;
use SpeedPuzzling\Web\Message\TakePersonOutOfVenue;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Repository\OnlineRaisedHandRepository;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Remove" a person (venue-parts.md §4 "Moderation", block 6) - by person, never by row: every participant row of the
 * same player in the event loses their voices, raised hands and lounge cameras (a host's camera stop stays) in every room
 * of the event; "for the rest of the event"
 * also stores a LiveVideoBan of the player (a guest: of the row) - LiveVideoKeys then refuses every key and
 * LoungeAccess every chat line and voice. Nothing of the round is touched. Logged. Answers the participant ids taken
 * out (lower case) - the caller removes them from the rooms.
 */
#[AsMessageHandler]
readonly final class TakePersonOutOfVenueHandler
{
    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private OnlineRaisedHandRepository $onlineRaisedHandRepository,
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
        private OnlineTableRepository $onlineTableRepository,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private PlayerRepository $playerRepository,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string>
     */
    public function __invoke(TakePersonOutOfVenue $message): array
    {
        $participant = $this->participantRepository->getOfCompetition($message->competitionId, $message->participantId);
        $rows = $this->participantRepository->samePersonInCompetition($participant);
        $ids = array_map(static fn (CompetitionParticipant $row): string => strtolower($row->id->toString()), $rows);
        $competitionId = $participant->competition->id->toString();

        foreach ($this->liveVideoVoiceRepository->ofParticipants($competitionId, $ids) as $voice) {
            $this->liveVideoVoiceRepository->delete($voice);
        }

        foreach ($this->onlineRaisedHandRepository->ofParticipants($competitionId, $ids) as $hand) {
            $this->onlineRaisedHandRepository->delete($hand);
        }

        foreach ($this->onlineLoungeCameraRepository->ofParticipants($competitionId, $ids) as $camera) {
            if ($camera->isShown()) {
                $this->onlineLoungeCameraRepository->delete($camera);
            }
        }

        // Off every table and knock of theirs (F3) - the caller takes them out of every video room of the event, tables too
        foreach ($this->onlineTableRepository->seatsOfParticipants($competitionId, $ids) as $seat) {
            $this->onlineTableRepository->deleteSeat($seat);
        }

        if ($message->forRestOfEvent) {
            $this->liveVideoBanRepository->save(new LiveVideoBan(
                id: Uuid::fromString($message->banId),
                competition: $participant->competition,
                participant: $participant,
                player: $participant->player,
                bannedBy: $this->playerRepository->get($message->hostPlayerId),
                bannedAt: $this->clock->now(),
                until: null,
            ));
        }

        $this->loungeLog->record(
            $participant->competition,
            $message->scope,
            $message->forRestOfEvent ? OnlineModerationActionType::Ban : OnlineModerationActionType::TakeOut,
            $message->hostPlayerId,
            $participant,
        );

        return $ids;
    }
}
