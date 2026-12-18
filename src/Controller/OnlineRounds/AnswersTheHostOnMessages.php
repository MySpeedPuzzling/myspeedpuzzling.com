<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a host's button in a round's messages box answers (venue-parts.md §2): to the box's own script
 * (online_messages_host_controller.js, `Accept: application/json`) `{level, message}` - the host stays on the control
 * room, its video and the list refresh themselves -, to a plain form post a flash and a 303 back to the control room.
 */
trait AnswersTheHostOnMessages
{
    // Stateless (an Origin check), like the venue's host forms
    public const string MESSAGES_CSRF_TOKEN_ID = 'submit';

    private function answerTheHostOnMessages(Request $request, string $roundId, string $level, string $message): Response
    {
        if (in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            $response = new JsonResponse(['level' => $level, 'message' => $message], $level === 'success' ? 200 : 422);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        $this->addFlash($level, $message);

        return $this->redirectToRoute('online_control_room', ['roundId' => $roundId, '_fragment' => 'online-messages'], Response::HTTP_SEE_OTHER);
    }
}
