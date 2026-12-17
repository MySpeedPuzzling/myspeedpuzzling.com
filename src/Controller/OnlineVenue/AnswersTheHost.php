<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a host's button on the attendance view answers (docs/features/online-competitions/venue.md §3): to the page's own
 * script (online_venue_live_controller.js, `Accept: application/json`) `{"level", "message"}` - the host stays where they
 * are in the queue, the list refreshes itself -, to a plain form post a flash and a 303 back to the queue.
 */
trait AnswersTheHost
{
    private function answerTheHost(Request $request, string $back, string $level, string $message): Response
    {
        if (in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            $response = new JsonResponse(['level' => $level, 'message' => $message]);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        $this->addFlash($level, $message);

        return $this->redirect($back, Response::HTTP_SEE_OTHER);
    }
}
