<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\LiveVideoMember;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\ForgetLiveVideoMember;
use SpeedPuzzling\Web\Message\RetryLiveVideoRemoval;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitApi;
use SpeedPuzzling\Web\Services\Stage\StageMeetingRemoval;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Minutes may have passed: whoever is let in again meanwhile - a guest invited and joined anew, a ban that is over - has the
 * same participant at RealtimeKit and stays. Deleted by somebody else in between: nothing to do. Still out = a studio guest
 * no longer joined, a ban, or a member of the public stage meeting StageMeetingRemoval::staysOut() keeps out (a guest not
 * standing on the Stage, anybody while spectators are off).
 */
#[AsMessageHandler]
readonly final class RetryLiveVideoRemovalHandler
{
    public function __construct(
        private LiveVideoMemberRepository $liveVideoMemberRepository,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private StudioInviteRepository $studioInviteRepository,
        private RealtimeKitApi $realtimeKitApi,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private StageMeetingRemoval $stageMeetingRemoval,
    ) {
    }

    /**
     * @throws RealtimeKitRequestFailed the queue tries again
     */
    public function __invoke(RetryLiveVideoRemoval $message): void
    {
        $member = $this->liveVideoMemberRepository->find($message->memberId);

        if ($member === null || $this->isStillOut($member) === false) {
            return;
        }

        $this->realtimeKitApi->deleteParticipant($member->room->providerMeetingId, $member->providerParticipantId);
        $this->messageBus->dispatch(new ForgetLiveVideoMember($member->id->toString()));
    }

    private function isStillOut(LiveVideoMember $member): bool
    {
        // The public stage meeting (venue-parts.md §3 "As built: S"): a guest who does not stand, anybody while spectators
        // are off - never left publishing to spectators after one refused delete
        if ($this->stageMeetingRemoval->staysOut($member)) {
            return true;
        }

        $participant = $member->participant;

        if ($participant === null) {
            return false;
        }

        $participantId = $participant->id->toString();
        $studioOf = LiveVideoScope::fromValue($member->room->scope)->studioRoundId();

        return ($studioOf !== null && $this->studioInviteRepository->isJoinedNow($studioOf, $participantId) === false)
            || $this->liveVideoBanRepository->isBanned(
                $participant->competition->id->toString(),
                $participantId,
                $participant->player?->id->toString(),
                $this->clock->now(),
            );
    }
}
