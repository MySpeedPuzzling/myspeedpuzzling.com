<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Message\EndLostStudioGuests;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\LiveVideo\StudioGuestPresence;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Two hosts' consoles may find the same guest gone at the same moment: the second one waits for the row and finds it ended.
 */
#[AsMessageHandler]
readonly final class EndLostStudioGuestsHandler
{
    public function __construct(
        private StudioInviteRepository $studioInviteRepository,
        private StudioGuestPresence $studioGuestPresence,
    ) {
    }

    /**
     * @return list<StudioInvite> the ones this message ended
     */
    public function __invoke(EndLostStudioGuests $message): array
    {
        $participantIds = $message->participantIds;
        // One order of the locks, whoever asks
        sort($participantIds);
        $ended = [];

        foreach ($participantIds as $participantId) {
            $invite = $this->studioInviteRepository->joinedOfForUpdate($message->roundId, $participantId);
            $lostAtMs = $invite === null ? null : $this->studioGuestPresence->lostAtMs($invite);

            if ($invite !== null && $lostAtMs !== null) {
                $invite->connectionLost(new DateTimeImmutable('@' . intdiv($lostAtMs, 1000)));
                $ended[] = $invite;
            }
        }

        return $ended;
    }
}
