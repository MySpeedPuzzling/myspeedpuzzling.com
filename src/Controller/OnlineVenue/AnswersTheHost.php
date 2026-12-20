<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a host's button on the attendance view answers (docs/features/online-competitions/venue.md §3): to the page's own
 * script (online_venue_live_controller.js, `Accept: application/json`) `{"level", "message", "card"}` - the host stays where
 * they are in the queue, the list refreshes itself -, to a plain form post a flash and a 303 back to the queue. `card` (null
 * for a refusal) takes the place of the answered row: who it was about, with "Undo" where the answer can be taken back
 * (online_venue/_answered.html.twig).
 */
trait AnswersTheHost
{
    private function answerTheHost(Request $request, string $back, string $level, string $message, null|string $card = null): Response
    {
        if (in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            $response = new JsonResponse(['level' => $level, 'message' => $message, 'card' => $card]);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        $this->addFlash($level, $message);

        return $this->redirect($back, Response::HTTP_SEE_OTHER);
    }

    /**
     * @param 'in'|'not_in'|'taken_back' $answer 'in' = a yes, with a tick - also to a pair (ConfirmVenuePartners)
     */
    private function answeredCard(string $answer, string $message, string $competitionId, null|string $undoParticipantId = null, null|string $name = null): string
    {
        return $this->renderView('online_venue/_answered.html.twig', [
            'answer' => $answer,
            'message' => $message,
            'competition_id' => $competitionId,
            'undo_participant_id' => $undoParticipantId,
            'name' => $name,
            'csrf_token_id' => OnlineVenueAnswerController::CSRF_TOKEN_ID,
        ]);
    }

    /**
     * What the host says about each partner the check-in named: round id => place among the names => value
     *
     * @return array<string, array<int, string>>
     */
    private static function perPartner(Request $request, string $field): array
    {
        $rounds = [];

        foreach ($request->request->all($field) as $roundId => $values) {
            foreach (is_array($values) ? $values : [] as $index => $value) {
                if (is_string($value)) {
                    $rounds[strtolower((string) $roundId)][(int) $index] = $value;
                }
            }
        }

        return $rounds;
    }
}
