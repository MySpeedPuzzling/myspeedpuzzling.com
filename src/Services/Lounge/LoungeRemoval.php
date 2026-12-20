<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\LiveKitRequestFailed;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Services\LiveKit\LiveKitApi;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Value\LiveKitIdentity;
use SpeedPuzzling\Web\Value\LiveVideoRoomKind;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Takes people out of the video rooms of a lounge day right after a host's "Remove" was committed (venue-parts.md §4
 * "Moderation"), outside the transaction (a slow API never holds a lock):
 * - RealtimeKit: their participants of the event deleted (RemoveFromLiveVideo - the REST call the ban already uses, it
 *   carries nothing of ours). Deleting a participant revokes every token RealtimeKit issued to it at once (Cloudflare's
 *   docs, "Delete Participant"), so an old key opens nothing; a ban refuses a new one (LiveVideoKeys).
 * - LiveKit: their camera and screen identities removed from the day's hall rooms (one per round, `round-{id}`).
 *   LiveKit keeps no list of removed people and checks a token's expiry only when connecting: a JWT a page kept still
 *   connects for up to 10 min after it was given or last refreshed (LiveKitTokens::HALL_PARTICIPANT_TTL_SECONDS, the
 *   refreshes LiveKit sends a joined connection), and a connection made that way is refreshed again by LiveKit - it
 *   stays until somebody removes it again. Only a page modified to keep and reuse an old token can do that; our own
 *   pages ask the key endpoint on every join, which refuses a ban (`video_banned`). "Only take out" lets them back
 *   with their next key, as meant.
 * Never fails the host's answer: a failure is logged (warning) and the host may press again.
 */
final readonly class LoungeRemoval
{
    public function __construct(
        private LiveVideoSettings $liveVideoSettings,
        private LiveKitApi $liveKitApi,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $participantIds
     */
    public function takeOut(LoungeDay $day, array $participantIds): void
    {
        if ($participantIds === []) {
            return;
        }

        try {
            if ($this->liveVideoSettings->isRealtimeKit()) {
                $this->messageBus->dispatch(new RemoveFromLiveVideo(competitionId: $day->competitionId, participantIds: $participantIds));

                return;
            }

            foreach ($day->roundIds() as $roundId) {
                foreach ($participantIds as $participantId) {
                    foreach ([LiveKitIdentity::participant($participantId), LiveKitIdentity::participantScreen($participantId)] as $identity) {
                        try {
                            $this->liveKitApi->removeParticipant(LiveVideoRoomKind::Hall->roomName($roundId), $identity);
                        } catch (LiveKitRequestFailed) {
                            // Not in that room (or the server down) - nothing to take out
                        }
                    }
                }
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not take somebody out of the lounge\'s video rooms', ['exception' => $exception]);
        }
    }
}
