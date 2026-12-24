<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use SpeedPuzzling\Web\Results\BroadcastSeatContext;
use SpeedPuzzling\Web\Services\Stage\StageHostApi;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The JSON endpoints of a commentator seat take either door (BroadcastSeatAccess): a link's token in the path - rate
 * limited per link as the program page (ProgramApi, a seat's link is one of its kind) - or a host's own seat under the
 * event's address, signed in (StageHostApi: the host's rights on every request, the CSRF header on a write). Every
 * refusal past the door is the same 404.
 */
final readonly class BroadcastSeatDoor
{
    public function __construct(
        private BroadcastSeatAccess $access,
        private ProgramApi $programApi,
        private StageHostApi $hostApi,
    ) {
    }

    public function open(Request $request, null|string $token, null|string $competitionId, bool $write): BroadcastSeatContext|JsonResponse
    {
        if ($token !== null) {
            $refused = $this->programApi->refusal($token);

            if ($refused !== null) {
                return $refused;
            }

            return $this->access->byToken($token) ?? ProgramApi::notFound();
        }

        if ($competitionId === null) {
            return ProgramApi::notFound();
        }

        $playerId = $this->hostApi->authorise($request, $competitionId, $write);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        return $this->access->ofHost(strtolower($competitionId), $playerId, $request->query->getString('day')) ?? ProgramApi::notFound();
    }
}
