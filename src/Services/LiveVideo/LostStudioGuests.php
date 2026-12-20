<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Message\EndLostStudioGuests;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Ends the studio guests who are gone (StudioGuestPresence) - no cron: whoever comes across them does it, the controllers
 * of the hosts' read, of the next invitation and of the guest's own key. Asks presence first and dispatches only when
 * somebody is gone, so a poll of the console costs no write; once committed they are taken out of the studio like a
 * thanked guest (StudioLiveUpdates::ended()) - the key they still have opens nothing.
 */
final readonly class LostStudioGuests
{
    public function __construct(
        private StudioGuestPresence $studioGuestPresence,
        private MessageBusInterface $messageBus,
        private StudioLiveUpdates $studioLiveUpdates,
    ) {
    }

    /**
     * The hosts' console reads the round's guests - every read while somebody is on air is noted (OnlineEventSigns)
     *
     * @param array<string, int> $joinedAtMs lower-case participant id => when they joined the round's studio
     * @return bool somebody was gone - what was read before is old
     */
    public function endOf(string $competitionId, string $roundId, array $joinedAtMs): bool
    {
        if ($joinedAtMs === []) {
            return false;
        }

        $this->studioGuestPresence->hostsLooked($competitionId);
        $lost = array_keys($this->studioGuestPresence->lostOf($competitionId, $joinedAtMs));

        if ($lost === []) {
            return false;
        }

        $this->end($roundId, $lost);

        return true;
    }

    /**
     * @return bool the invitation's guest was gone
     */
    public function endIfLost(StudioInvite $invite): bool
    {
        if ($this->studioGuestPresence->lostAtMs($invite) === null) {
            return false;
        }

        $this->end($invite->round->id->toString(), [$invite->participant->id->toString()]);

        return true;
    }

    /**
     * @param list<string> $participantIds
     */
    private function end(string $roundId, array $participantIds): void
    {
        /** @var list<StudioInvite> $ended */
        $ended = $this->messageBus->dispatch(new EndLostStudioGuests($roundId, $participantIds))->last(HandledStamp::class)?->getResult() ?? [];

        foreach ($ended as $invite) {
            $this->studioLiveUpdates->ended($invite);
        }
    }
}
