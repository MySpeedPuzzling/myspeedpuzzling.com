<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Message\DeleteOnlineMessage;
use SpeedPuzzling\Web\Services\Lounge\LoungeParticipantApi;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The person takes back their own lounge message (venue-parts.md §4 "Chat") - `POST
 * /api/compete/{token}/lounge/delete` `{id}` → `{id, done}` (200 refusals: `taken` = not theirs, `not_found`). Signals
 * `online.lounge`: open pages drop it on their next read.
 */
final class ApiLoungeDeleteController extends AbstractController
{
    public function __construct(
        private readonly LoungeParticipantApi $lounge,
        private readonly LoungeSignal $signal,
    ) {
    }

    #[Route(path: '/api/compete/{token}/lounge/delete', name: 'compete_api_lounge_delete', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $write = $this->lounge->write($request, $token);

        if ($write instanceof JsonResponse) {
            return $write;
        }

        [$access, $day, $body] = $write;
        $id = $body['id'] ?? null;

        if (!is_string($id)) {
            return $this->lounge->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = $this->lounge->dispatch(new DeleteOnlineMessage(
            competitionId: $access->competition->id->toString(),
            messageId: $id,
            participantId: $access->participant->id->toString(),
            hostPlayerId: null,
        ), ['id' => strtolower($id)]);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $this->signal->chatChanged($day);

        return $this->lounge->json(['id' => strtolower($id), 'done' => true]);
    }
}
