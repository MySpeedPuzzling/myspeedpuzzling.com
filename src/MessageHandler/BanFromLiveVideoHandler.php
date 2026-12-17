<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LiveVideoBan;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\BanFromLiveVideo;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stores the ban - of the participant and, when the row is a player's, of the player too (every participant row of
 * theirs in the event).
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
    }
}
