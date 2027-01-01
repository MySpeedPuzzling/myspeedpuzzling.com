<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;

/**
 * Deletes the people of a meeting at RealtimeKit (docs/features/online-competitions/venue.md §2.8): it keeps every
 * participant with the random number we gave them (LiveVideoIdentity) until we delete them.
 *
 * - RealtimeKit's own list decides who is there, not `live_video_member`: a participant whose row was never written or is
 *   gone (a race, a failed deletion) is there too.
 * - Hidden viewers of the public watch page stay: their number is made anew for every visit and kept nowhere, so it
 *   leads to nobody, and there can be thousands. A participant who only listened (`l:`) is somebody and goes.
 * - Read again until the list has nobody left, so a participant made meanwhile is not missed.
 *
 * What RealtimeKit keeps about past calls (its sessions) cannot be deleted by anybody but Cloudflare.
 */
readonly final class LiveVideoPeopleRemoval
{
    private const int MAX_READS = 3;

    public function __construct(
        private RealtimeKitApi $realtimeKitApi,
    ) {
    }

    /**
     * @return int how many participants were deleted - nobody of the event is left in the meeting
     *
     * @throws RealtimeKitRequestFailed somebody may be left, ask again later
     */
    public function from(string $meetingId): int
    {
        $deleted = [];

        for ($read = 1; $read <= self::MAX_READS; $read++) {
            $people = array_keys(array_filter(
                $this->participants($meetingId),
                static fn (string $customParticipantId): bool => LiveVideoIdentity::isViewer($customParticipantId) === false,
            ));

            if ($people === []) {
                return count($deleted);
            }

            $failure = null;

            foreach ($people as $participantId) {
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
