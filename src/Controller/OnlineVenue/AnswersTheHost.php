<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Exceptions\VenueTogetherNotConfirmed;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTogetherWords;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a host's button on the attendance view answers (docs/features/online-competitions/venue.md §3): to the page's own
 * script (online_venue_live_controller.js, `Accept: application/json`) `{"level", "message", "card"}` - the host stays where
 * they are in the queue, the list refreshes itself -, to a plain form post a 303 back to the same place in the queue: to
 * the answer's words right above the group it came from (OnlineVenueAnswerController::ANSWER_FLASH / ANSWER_PLACE - a flash
 * above the page would be out of sight). `card` (null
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

        // `at`: the group the answer came from (the anchor of $back) - the words stand right above it
        [$page, $at] = explode('#', $back, 2) + [1 => null];
        $this->addFlash(OnlineVenueAnswerController::ANSWER_FLASH, ['level' => $level, 'message' => $message, 'at' => $at]);

        return $this->redirect($page . '#' . OnlineVenueAnswerController::ANSWER_PLACE, Response::HTTP_SEE_OTHER);
    }

    /**
     * Somebody would join a pair/team that plays or has finished already (venue-parts.md §9): nothing changed, the host reads
     * what it means and sends the same answer again with `together[]`. To the script `{"level": "question", "title", "message",
     * "yes", "together"}`, to a plain form a page with the question
     */
    private function askTheHost(Request $request, string $back, VenueTogetherNotConfirmed $question, VenueTogetherWords $together): Response
    {
        $words = $together->of($question->questions);

        if (in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            $response = new JsonResponse(['level' => 'question', 'title' => $words['title'], 'message' => implode("\n\n", $words['lines']), 'yes' => $words['yes'], 'together' => $words['keys'], 'card' => null]);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        $sent = $request->request->all();
        unset($sent['together']);
        $fields = [];

        // Back as a form sends them: name=value, decoded
        foreach (array_filter(explode('&', http_build_query($sent))) as $pair) {
            [$name, $value] = array_map(urldecode(...), explode('=', $pair, 2) + [1 => '']);
            $fields[] = ['name' => $name, 'value' => $value];
        }

        $response = $this->render('online_venue/together.html.twig', ['words' => $words, 'fields' => $fields, 'back' => $back], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @return list<string> what the host read and confirmed (VenueTogetherQuestion::$key)
     */
    private static function togetherConfirmed(Request $request): array
    {
        return array_values(array_filter($request->request->all('together'), is_string(...)));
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
