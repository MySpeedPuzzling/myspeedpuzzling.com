<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Message\StopLiveVideoVoice;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A guest leaves the stage (venue-parts.md §3 "People on the stage": "Thank you or Leave the stage takes both back"),
 * for the guest's own "Leave the stage" (AnswerStageInvite) and a host's "Thank you" or withdrawal (EndStageGuest), under
 * the stage's and the lounge's locks: the invitation ends (one that ran out is written as expired), they go off the
 * spotlight and their voice is taken back (StopLiveVideoVoice, not logged as a host's mute), and the lounge camera the stage
 * turned on goes off as their own "off" (HideLoungeCamera - one they had on before stays). They stay in the hall.
 */
final readonly class StageGuestLeaves
{
    public function __construct(
        private StageSpotlight $stageSpotlight,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool whether the guest stood on the stage (or was asked) until now - false for an invitation over already
     */
    public function leave(LoungeDay $day, StudioInvite $invite, null|Player $host): bool
    {
        $now = $this->clock->now();
        $status = $invite->statusAt($now);

        if ($status === StudioInviteStatus::Expired) {
            $invite->expire();

            return false;
        }

        if ($status !== StudioInviteStatus::Invited && $status !== StudioInviteStatus::Joined) {
            return false;
        }

        $invite->end($now);

        if ($status === StudioInviteStatus::Joined) {
            $participantId = $invite->participant->id->toString();
            $this->stageSpotlight->remove($this->stageSpotlight->stageOf($day), $participantId, $host);

            // The voice the stage opened goes; one of their own, open before the Join, stays (AllowLiveVideoVoice left it as
            // it was then - its moment is older than the Join's)
            $voice = $this->liveVideoVoiceRepository->ofParticipant(strtolower($day->scope), $participantId);
            $theirsBefore = $voice !== null && $invite->answeredAt !== null && $voice->allowedAt < $invite->answeredAt;

            if ($theirsBefore === false) {
                $this->messageBus->dispatch(new StopLiveVideoVoice(
                    scope: $day->scope,
                    customParticipantId: '',
                    competitionId: $day->competitionId,
                    participantId: $participantId,
                ));
            }

            // The lounge camera the stage turned on goes off with it - also with their page closed - and stays off as
            // their own "off", as the open page's own Off leaves it: a page opened later never turns it on by itself
            // ("camera as it was" skips an own off), so the lounge never sees a camera they did not choose there. One they
            // had on before stays
            if ($invite->loungeCameraBefore === false) {
                $this->messageBus->dispatch(new HideLoungeCamera($day->competitionId, $day->scope, $participantId, byPerson: true));
            }
        }

        return true;
    }
}
