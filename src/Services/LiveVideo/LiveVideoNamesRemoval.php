<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;

/**
 * Deletes the people of a meeting at RealtimeKit (docs/features/online-competitions/venue.md §2.7): it keeps every
 * participant with the name we sent until we delete them.
 *
 * - RealtimeKit's own list decides who is there, not `live_video_member`: a participant whose row was never written or is
 *   gone (a race, a failed deletion) has a name too.
 * - Hidden viewers of the public watch page stay: they are called "Viewer" under a random id, there can be thousands, and
 *   nothing about them leads to a person.
 * - Read again until the list has nobody left, so a participant made meanwhile is not missed.
 *
 * What RealtimeKit keeps about past calls (its sessions) cannot be deleted by anybody but Cloudflare.
 */
readonly final class LiveVideoNamesRemoval
{
    private const int MAX_READS = 3;

    public function __construct(
        private RealtimeKitApi $realtimeKitApi,
    ) {
    }

    /**
     * @return int how many participants were deleted - nobody with a name is left in the meeting
     *
     * @throws RealtimeKitRequestFailed somebody may be left, ask again later
     */
    public function from(string $meetingId): int
    {
        $deleted = [];

        for ($read = 1; $read <= self::MAX_READS; $read++) {
            $named = array_keys(array_filter(
                $this->participants($meetingId),
                static fn (string $customParticipantId): bool => LiveVideoIdentity::isViewer($customParticipantId) === false,
            ));

            if ($named === []) {
                return count($deleted);
            }

            $failure = null;

            foreach ($named as $participantId) {
                try {
                    $this->realtimeKitApi->deleteParticipant($meetingId, $participantId);
                    $deleted[$participantId] = true;
                } catch (RealtimeKitRequestFailed $e) {
                    if ($e->concernsEveryCall()) {
                        throw $e;
                    }

                    // One of them: the others can go
                    $failure ??= $e;
                }
            }

            if ($failure !== null) {
                throw $failure;
            }
        }

        throw RealtimeKitRequestFailed::unexpected('participants');
    }

    /**
     * @return array<string, string>
     *
     * @throws RealtimeKitRequestFailed
     */
    private function participants(string $meetingId): array
    {
        try {
            return $this->realtimeKitApi->participants($meetingId);
        } catch (RealtimeKitRequestFailed $e) {
            // A meeting that is gone has nobody in it - but a 404 alone never says so (RealtimeKitApi::meetingExists())
            if ($e->isNotFound() && $this->realtimeKitApi->meetingExists($meetingId) === false) {
                return [];
            }

            throw $e;
        }
    }
}
