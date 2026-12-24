<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\StudioInviteNotFound;
use SpeedPuzzling\Web\Message\EndStudioGuest;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Results\EndedStudioGuest;
use SpeedPuzzling\Web\Services\LiveVideo\StudioLiveUpdates;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Value\StudioPlace;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Who is removed from the video ("Remove from video" - the studio's button, `online_live_video_ban`) leaves every
 * invitation of theirs that is open - by person, like the ban (every row of the same player in the event): a stage's
 * through StageGuestActs::thank() (StageGuestLeaves: off the spotlight, their voice back, the camera as it was), a
 * studio's as the host's Thank you (EndStudioGuest, then StudioLiveUpdates::ended()). Without it a removed guest stayed
 * `joined` - "On air" or "Connection lost" in the lists until LostStudioGuests noticed their page gone.
 *
 * Called right after the ban was committed (nothing reopens: LiveVideoKeys refuses the banned a key), each ending in its
 * own transaction with its own locks (EndStageGuest: StageLock, then LoungeLock) - never inside the ban's.
 *
 * `stageOnly`: a host's Mute and the lounge's take out / ban (OnlineModerationActController, OnlineLiveVideoVoiceController)
 * end the stage too - standing is the invitation, never the voice (StageGuests), so the voice's end alone no longer does.
 */
final readonly class RemovedGuestsLeave
{
    public function __construct(
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private StudioInviteRepository $studioInviteRepository,
        private StageGuestActs $stageGuestActs,
        private LoungeDays $loungeDays,
        private StudioLiveUpdates $studioLiveUpdates,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function leave(string $competitionId, string $participantId, string $hostPlayerId, bool $stageOnly = false): void
    {
        $participant = $this->competitionParticipantRepository->getOfCompetition($competitionId, $participantId);
        $ids = array_map(
            static fn ($row): string => $row->id->toString(),
            $this->competitionParticipantRepository->samePersonInCompetition($participant),
        );

        foreach ($this->studioInviteRepository->openOfParticipants($ids) as $invite) {
            if ($stageOnly && $invite->place !== StudioPlace::Stage) {
                continue;
            }

            $this->end($invite, $hostPlayerId);
        }
    }

    private function end(StudioInvite $invite, string $hostPlayerId): void
    {
        $inviteId = $invite->id->toString();

        if ($invite->place === StudioPlace::Stage) {
            $day = $this->loungeDays->ofRound($invite->round);

            if ($day !== null) {
                $this->stageGuestActs->thank($day, $inviteId, $hostPlayerId);
            }

            return;
        }

        try {
            $ended = $this->messageBus->dispatch(new EndStudioGuest($inviteId, $hostPlayerId))->last(HandledStamp::class)?->getResult();
        } catch (StudioInviteNotFound) {
            return;
        }

        if ($ended instanceof EndedStudioGuest) {
            $this->studioLiveUpdates->ended($ended->invite, $ended->wasOnAir);
        }
    }
}
