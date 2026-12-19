<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Message\ShowLoungeCamera;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\Lounge\LoungeParticipantApi;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The person's camera in the lounge (venue-parts.md §4 "As built: F2") - `POST /api/compete/{token}/lounge/camera`
 * `{action: on|off}` → `{done: true, status: on|off}` or `{done: false, refused}` (200): `closed`, `taken_out`,
 * `still_solving`, `not_in_room` (no video for them - a simple timer: the same refusal for both providers),
 * `camera_stopped` (a host stopped it), `hands_only`. **The server decides** (ShowLoungeCameraHandler under the lounge's
 * lock); the page publishes the camera for the lounge only while a fresh `venue` read lists it, and every page receives
 * only the cameras it lists. Every change signals `online.venue` after the commit.
 */
final class ApiLoungeCameraController extends AbstractController
{
    public function __construct(
        private readonly LoungeParticipantApi $lounge,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LoungeSignal $signal,
    ) {
    }

    #[Route(path: '/api/compete/{token}/lounge/camera', name: 'compete_api_lounge_camera', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $write = $this->lounge->write($request, $token);

        if ($write instanceof JsonResponse) {
            return $write;
        }

        [$access, $day, $body] = $write;
        $action = $body['action'] ?? null;

        if (!in_array($action, ['on', 'off'], true)) {
            return $this->lounge->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $competitionId = $access->competition->id->toString();
        $participantId = $access->participant->id->toString();

        if ($action === 'off') {
            $changed = $this->lounge->dispatch(new HideLoungeCamera($competitionId, $day->scope, $participantId));

            if ($changed instanceof JsonResponse) {
                return $changed;
            }

            if ($changed === true) {
                $this->signal->venueChanged($day);
            }

            return $this->lounge->json(['done' => true, 'status' => 'off']);
        }

        $round = $access->round;
        assert($round !== null); // a lounge day comes from the link's round

        $shown = $this->lounge->dispatch(new ShowLoungeCamera(
            competitionId: $competitionId,
            scope: $day->scope,
            roundId: $round->id->toString(),
            participantId: $participantId,
            // No video for them (a simple-timer round, no entry, video off): nobody could see it - `not_in_room`
            identity: $this->liveVideoKeys->hallIdentityOf($access),
            presenceKey: $access->team?->id->toString() ?? $participantId,
        ));

        if ($shown instanceof JsonResponse) {
            return $shown;
        }

        $this->signal->venueChanged($day);

        return $this->lounge->json(['done' => true, 'status' => 'on']);
    }
}
