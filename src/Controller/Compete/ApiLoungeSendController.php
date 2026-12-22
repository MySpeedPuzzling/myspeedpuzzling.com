<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Message\SendLoungeMessage;
use SpeedPuzzling\Web\Services\Lounge\LoungeParticipantApi;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A line in the lounge's chat (venue-parts.md §4 "Chat") - `POST /api/compete/{token}/lounge` `{id, text}` →
 * `{id, done: true}` or `{id, done: false, refused}` (200: `too_soon` = the page keeps it and sends it when the pace
 * allows, `still_solving`, `closed`, `taken_out`, `chat_closed`, `empty`, `too_long`, `taken`). Limited per link like
 * events, besides the chat's pace. A new line signals `online.lounge` after the commit.
 */
final class ApiLoungeSendController extends AbstractController
{
    public function __construct(
        private readonly LoungeParticipantApi $lounge,
        private readonly LoungeSignal $signal,
    ) {
    }

    #[Route(path: '/api/compete/{token}/lounge', name: 'compete_api_lounge_send', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $write = $this->lounge->write($request, $token);

        if ($write instanceof JsonResponse) {
            return $write;
        }

        [$access, $day, $body] = $write;
        $id = $body['id'] ?? null;
        $text = $body['text'] ?? null;
        // A table's chat (F3): `tableId` of the table they sit at
        $tableId = is_string($body['tableId'] ?? null) ? $body['tableId'] : null;

        if (!is_string($id) || !is_string($text)) {
            return $this->lounge->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $round = $access->round;
        assert($round !== null);

        $new = $this->lounge->dispatch(new SendLoungeMessage(
            messageId: $id,
            competitionId: $access->competition->id->toString(),
            scope: $day->scope,
            roundId: $round->id->toString(),
            participantId: $access->participant->id->toString(),
            hostPlayerId: null,
            text: $text,
            tableId: $tableId,
        ), ['id' => strtolower($id)]);

        if ($new instanceof JsonResponse) {
            return $new;
        }

        if ($new === true) {
            $this->signal->chatChanged($day, $tableId);
        }

        return $this->lounge->json(['id' => strtolower($id), 'done' => true]);
    }
}
