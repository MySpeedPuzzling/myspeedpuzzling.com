<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\StudioInviteNotFound;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Message\AnswerStageInvite;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\Stage\StageGuestRules;
use SpeedPuzzling\Web\Services\Stage\StageGuests;
use SpeedPuzzling\Web\Services\Stage\StageGuestLeaves;
use SpeedPuzzling\Web\Services\Stage\StageSpotlight;
use SpeedPuzzling\Web\Value\StageGuestAnswer;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The guest's answer to an invitation to the stage (venue-parts.md §3 "People on the stage", AnswerStageInvite):
 *
 * - `join`: the invitation must still wait for its answer (a double tap answers the same again); then the rules of
 *   who may stand on the stage are asked again (StageGuestRules - solving, taken out, closed, outside the hall), and at
 *   most StageGuests::MAX may stand there (who does not any more is taken off first). Joined: their voice is let in
 *   (AllowLiveVideoVoice - the lounge's "Let speak", by the host who asked) and they stand in the spotlight;
 * - `decline`: "Not now";
 * - `leave`: off the spotlight and their voice taken back (StageGuestLeaves) - a repeat answers as it is.
 *
 * Only an invitation of the link's participant and to the stage (else not found). Under the stage's and the lounge's
 * locks; the nested voice message passes under the lounge's lock this holds.
 */
#[AsMessageHandler]
readonly final class AnswerStageInviteHandler
{
    public function __construct(
        private StudioInviteRepository $studioInviteRepository,
        private StageGuestRules $stageGuestRules,
        private StageSpotlight $stageSpotlight,
        private StageGuestLeaves $stageGuestLeaves,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
    ) {
    }

    /**
     * @throws StudioInviteNotFound
     * @throws StudioInviteRefused
     */
    public function __invoke(AnswerStageInvite $message): StudioInvite
    {
        $invite = $this->studioInviteRepository->getOnStageForUpdate($message->inviteId);
        $participantId = $invite->participant->id->toString();

        if ($participantId !== strtolower($message->participantId)) {
            throw new StudioInviteNotFound();
        }

        $day = $this->stageGuestRules->dayOf($message->competitionId, $message->scope, $invite->round)
            ?? throw new StudioInviteNotFound();
        $now = $this->clock->now();
        $status = $invite->statusAt($now);

        if ($message->answer === StageGuestAnswer::Leave) {
            if ($status !== StudioInviteStatus::Joined && $status !== StudioInviteStatus::Ended) {
                throw StudioInviteRefused::because(StudioInviteRefused::NOT_OPEN);
            }

            $this->stageGuestLeaves->leave($day, $invite, null);

            return $invite;
        }

        $join = $message->answer === StageGuestAnswer::Join;

        if ($status === ($join ? StudioInviteStatus::Joined : StudioInviteStatus::Declined)) {
            return $invite;
        }

        if ($status === StudioInviteStatus::Expired) {
            throw StudioInviteRefused::because(StudioInviteRefused::EXPIRED);
        }

        if ($status !== StudioInviteStatus::Invited) {
            throw StudioInviteRefused::because(StudioInviteRefused::NOT_OPEN);
        }

        if ($join === false) {
            $invite->decline($now);

            return $invite;
        }

        $this->stageGuestRules->assertMayStand($day, $invite->participant, $invite->round, $message->identity);

        $stage = $this->stageSpotlight->stageOf($day);

        if (count($this->stageSpotlight->tidy($day, $stage, null)) >= StageGuests::MAX) {
            throw StudioInviteRefused::because(StudioInviteRefused::STAGE_FULL);
        }

        $invite->join($now);
        $invite->cameOnAir($now);
        // Their page turns the lounge camera on for the stage: leaving turns off only one they had not on already
        $invite->joinedWithLoungeCamera($this->onlineLoungeCameraRepository->of($message->scope, $message->participantId)?->isShown() === true);

        // Their voice - the lounge's "Let speak" by the host who asked (logged as theirs)
        $this->messageBus->dispatch(new AllowLiveVideoVoice(
            competitionId: $message->competitionId,
            scope: $day->scope,
            customParticipantId: (string) $message->identity,
            allowedByPlayerId: $invite->invitedBy?->id->toString(),
            participantId: $participantId,
            presenceRoundId: $message->presenceRoundId,
            presenceKey: $message->presenceKey,
        ));

        $this->stageSpotlight->add($stage, $participantId, null);

        return $invite;
    }
}
