<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Takes people out of the video rooms of a lounge day right after a host's "Remove" was committed (venue-parts.md §4
 * "Moderation"), outside the transaction (a slow API never holds a lock): their participants of the event are deleted
 * (RemoveFromLiveVideo - the REST call the ban already uses, it carries nothing of ours). Deleting a participant revokes
 * every token RealtimeKit issued to it at once (Cloudflare's docs, "Delete Participant"), so an old key opens nothing; a
 * ban refuses a new one (LiveVideoKeys).
 * Never fails the host's answer: a failure is logged (warning) and the host may press again.
 */
final readonly class LoungeRemoval
{
    public function __construct(
        private LiveVideoSettings $liveVideoSettings,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $participantIds
     */
    public function takeOut(LoungeDay $day, array $participantIds): void
    {
        if ($participantIds === [] || $this->liveVideoSettings->isAvailable() === false) {
            return;
        }

        try {
            $this->messageBus->dispatch(new RemoveFromLiveVideo(competitionId: $day->competitionId, participantIds: $participantIds));
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not take somebody out of the lounge\'s video rooms', ['exception' => $exception]);
        }
    }
}
