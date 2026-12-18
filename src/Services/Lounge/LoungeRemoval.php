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
use SpeedPuzzling\Web\Value\LiveKitRoomKind;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Takes people out of the video rooms of a lounge day right after a host's "Remove" was committed (venue-parts.md §4
 * "Moderation"), outside the transaction (a slow API never holds a lock):
 * - RealtimeKit: their participants of the event deleted (RemoveFromLiveVideo - the REST call the ban already uses, it
 *   carries nothing of ours). Deleting a participant revokes every token RealtimeKit issued to it at once (Cloudflare's
 *   docs, "Delete Participant"), so an old key opens nothing; a ban refuses a new one (LiveVideoKeys).
 * - LiveKit: their camera and screen identities removed from the day's hall rooms (one per round, `round-{id}`).
 *   LiveKit keeps no list of removed people: a JWT the page kept still connects until it expires - a participant's hall
 *   token lives LiveKitTokens::HALL_PARTICIPANT_TTL_SECONDS (10 min), and the tokens LiveKit refreshed for the joined
 *   connection at most 10 min after the removal. Our own pages never use an old one: every join asks the key endpoint,
 *   which refuses a ban (`video_banned`). "Only take out" lets them back with their next key, as meant.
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
                            $this->liveKitApi->removeParticipant(LiveKitRoomKind::Hall->roomName($roundId), $identity);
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
