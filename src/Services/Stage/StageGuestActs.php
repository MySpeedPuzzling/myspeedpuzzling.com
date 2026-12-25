<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Exceptions\StudioInviteNotFound;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\Message\AskToStage;
use SpeedPuzzling\Web\Message\EndStageGuest;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A host's "Ask to the stage" and "Thank you" (venue-parts.md §3 "People on the stage") for both of their places - the
 * stage page (OnlineStageActController, acts `ask_guest` / `thank_guest`) and the lounge's moderation lists
 * (OnlineStageGuestFormController): the person's link resolved as their own page does (the lounge's Let speak rule -
 * the round of their personal link that day, its hall id), the message, then the signals once committed: the guest's
 * page learns of the invitation from the stage read (StageInviteSignal - one cache read, no statement), every page reads
 * the stage and the lounge again. Each answers the refusal (one of REFUSALS), null = done.
 */
final readonly class StageGuestActs
{
    // Each has its words: online_stage.guests.refused.<reason>
    public const array REFUSALS = [
        'not_found', 'not_in_room', 'still_solving', 'closed', 'taken_out', 'solved_ahead', StageGuestRules::CAMERA_NOT_READY,
        StageGuestRules::DRAFT_TEAM_ONLY,
        StudioInviteRefused::STAGE_FULL, StudioInviteRefused::ALREADY_INVITED,
    ];

    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private OnlineAccess $onlineAccess,
        private LiveVideoKeys $liveVideoKeys,
        private MessageBusInterface $messageBus,
        private StageInviteSignal $stageInviteSignal,
        private StageSignal $stageSignal,
        private LoungeSignal $loungeSignal,
        private StageMeetingRemoval $stageMeetingRemoval,
    ) {
    }

    public function ask(LoungeDay $day, string $participantId, string $hostPlayerId): null|string
    {
        if (Uuid::isValid($participantId) === false) {
            return 'not_found';
        }

        $link = $this->linkOf($day, $participantId);

        if ($link === null || $link->round === null) {
            return 'not_in_room';
        }

        try {
            $invite = $this->dispatch(new AskToStage(
                inviteId: Uuid::uuid7()->toString(),
                competitionId: $day->competitionId,
                scope: $day->scope,
                roundId: $link->round->id->toString(),
                participantId: $participantId,
                identity: $this->liveVideoKeys->hallIdentityOf($link),
                hostPlayerId: $hostPlayerId,
            ));
        } catch (StudioInviteRefused $refused) {
            return $refused->reason;
        }

        $this->stageInviteSignal->raise($invite, $day->scope, StudioInvite::EXPIRES_AFTER_SECONDS);
        $this->signalled($day);

        return null;
    }

    public function thank(LoungeDay $day, string $inviteId, null|string $hostPlayerId): null|string
    {
        if (Uuid::isValid($inviteId) === false) {
            return 'not_found';
        }

        try {
            $invite = $this->dispatch(new EndStageGuest($day->competitionId, $day->scope, strtolower($inviteId), $hostPlayerId));
        } catch (StudioInviteNotFound) {
            return 'not_found';
        }

        $this->stageInviteSignal->clear($invite, $day->scope);
        $this->signalled($day);
        // Out of the public stage meeting too, whatever their page does (spectators never see a thanked guest)
        $this->stageMeetingRemoval->tidy($invite->round);

        return null;
    }

    private function signalled(LoungeDay $day): void
    {
        $this->stageSignal->changed($day);
        $this->loungeSignal->venueChanged($day);
    }

    /**
     * @throws StudioInviteRefused
     * @throws StudioInviteNotFound
     */
    private function dispatch(object $message): StudioInvite
    {
        try {
            $invite = $this->messageBus->dispatch($message)->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            throw $previous instanceof StudioInviteRefused || $previous instanceof StudioInviteNotFound ? $previous : $failed;
        }

        assert($invite instanceof StudioInvite);

        return $invite;
    }

    /**
     * What the participant's personal link resolves to now (OnlineAccess, as their own page) - null without a link, or
     * when that round is not one of this day's (the lounge's Let speak rule)
     */
    private function linkOf(LoungeDay $day, string $participantId): null|OnlineAccessContext
    {
        $token = $this->participantRepository->getOfCompetition($day->competitionId, $participantId)->onlineToken;

        if ($token === null) {
            return null;
        }

        try {
            $link = $this->onlineAccess->forToken($token);
        } catch (OnlineLinkNotFound) {
            return null;
        }

        return $link->round !== null && in_array(strtolower($link->round->id->toString()), $day->roundIds(), true) ? $link : null;
    }
}
