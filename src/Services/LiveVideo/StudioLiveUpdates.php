<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What the studio's invitations tell the outside world once they are committed (contract phase-1b.md §4) - called by
 * the controllers after dispatch() returned, never by a handler (a handler's transaction may still roll back), like the
 * Mercure publishing of OfficialResultsLiveUpdates:
 * - invited(): the heartbeat's signal (StudioInviteSignal) for as long as the invitation waits - its `studioInviteId` is
 *   the way the invitation arrives -, and a public hint on the round's stopwatch topic, `{type: "online.studio",
 *   roundId}`, no ids in it, so a phone asks its heartbeat at once;
 * - answered(): the signal goes;
 * - ended(): the signal goes, and the guest's participant in the studio is deleted (RemoveFromLiveVideo, venue.md §2.4):
 *   every connection and key of theirs there is gone at once - a studio key alone never puts anybody back on air.
 *
 * Nothing here fails a request: a failure is logged - at info when the participant learns it another way (the heartbeat,
 * the state), at warning when it may leave a guest on air.
 */
final readonly class StudioLiveUpdates
{
    public const string HINT_TYPE = 'online.studio';

    public function __construct(
        private StudioInviteSignal $studioInviteSignal,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private LiveVideoSettings $liveVideoSettings,
        private HubInterface $hub,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function invited(StudioInvite $invite): void
    {
        $roundId = $invite->round->id->toString();
        $participantId = $invite->participant->id->toString();

        $this->studioInviteSignal->raise(
            $roundId,
            $participantId,
            $invite->id->toString(),
            $invite->expiresAt()->getTimestamp() - $this->clock->now()->getTimestamp(),
        );

        $this->hint($roundId);
    }

    public function answered(StudioInvite $invite): void
    {
        $this->studioInviteSignal->clear($invite->round->id->toString(), $invite->participant->id->toString(), $invite->id->toString());
    }

    /**
     * `$wasOnAir` = this end took the guest off air (EndedStudioGuest::$wasOnAir): only then is their studio participant
     * deleted - a stale or second "Thank you" of an invitation over already must never take out the person who came back
     * on air meanwhile with a newer invitation (the participant is per person and room, not per invitation)
     */
    public function ended(StudioInvite $invite, bool $wasOnAir = true): void
    {
        $roundId = $invite->round->id->toString();
        $participantId = $invite->participant->id->toString();

        $this->studioInviteSignal->clear($roundId, $participantId, $invite->id->toString());

        // Without live video nobody is on air - "Leave the studio" is stored all the same
        if ($wasOnAir && $this->liveVideoSettings->isAvailable()) {
            $this->removeFromStudio($invite);
        }
    }

    private function hint(string $roundId): void
    {
        try {
            $this->hub->publish(new Update(
                OfficialResultsSubscription::stopwatchTopic($roundId),
                json_encode(['type' => self::HINT_TYPE, 'roundId' => $roundId], JSON_THROW_ON_ERROR),
                private: false,
            ));
        } catch (\Throwable $e) {
            $this->logger->info('The studio hint was not published - the participant\'s heartbeat brings the invitation', [
                'round_id' => $roundId,
                'exception' => $e,
            ]);
        }
    }

    private function removeFromStudio(StudioInvite $invite): void
    {
        $roundId = $invite->round->id->toString();

        try {
            $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $invite->round->competition->id->toString(),
                participantIds: [$invite->participant->id->toString()],
                scope: LiveVideoScope::studio($roundId)->value,
            ));
        } catch (\Throwable $e) {
            $this->logger->warning('Taking a thanked guest out of the studio failed - they may still be on air', [
                'round_id' => $roundId,
                'invite_id' => $invite->id->toString(),
                'exception' => $e,
            ]);
        }
    }
}
