<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\UnofficialResults;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\AnswerUnofficialResult;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultDispatcher;
use SpeedPuzzling\Web\Value\UnofficialResultInput;
use SpeedPuzzling\Web\Value\UnofficialResultAnswer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A host's Accept / Refuse / Correct of an unofficial result on the results desk (venue-parts.md §5) - a plain form POST
 * (`answer` = accept|refuse|correct; Correct sends the result fields too) answered by a 303 back to the desk's section
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AnswerUnofficialResultController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly UnofficialResultDispatcher $dispatcher,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/manage-round-results/{roundId}/unofficial/{resultId}/answer',
        name: 'results_desk_unofficial_answer',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'roundId' => FirstTryConflictsController::ID_REQUIREMENT,
            'resultId' => FirstTryConflictsController::ID_REQUIREMENT,
        ],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId, string $resultId): Response
    {
        $round = $this->roundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $back = $this->generateUrl('results_desk', ['roundId' => $round->id->toString()]) . '#unofficial-results';
        $answer = UnofficialResultAnswer::tryFrom((string) $request->request->get('answer'));

        if ($profile === null || $answer === null || $this->isCsrfTokenValid('unofficial_results_' . $round->id->toString(), (string) $request->request->get('_token')) === false) {
            $this->addFlash('danger', $this->translator->trans('unofficial_results.desk.expired'));

            return new RedirectResponse($back, Response::HTTP_SEE_OTHER);
        }

        $input = $answer === UnofficialResultAnswer::Correct ? UnofficialResultInput::fromPost($request->request) : null;

        $refusal = $this->dispatcher->dispatch(new AnswerUnofficialResult(
            resultId: $resultId,
            competitionId: $competitionId,
            roundId: $round->id->toString(),
            hostPlayerId: $profile->playerId,
            answer: $answer,
            names: $input?->names,
            seconds: $input?->seconds,
            piecesPlaced: $input?->piecesPlaced,
            missingPieces: $input?->missingPieces,
        ));

        if ($refusal !== null) {
            $this->addFlash('danger', $this->translator->trans($refusal->translationKey()));
        } else {
            $this->addFlash('success', $this->translator->trans('unofficial_results.desk.answered.' . $answer->value));
        }

        return new RedirectResponse($back, Response::HTTP_SEE_OTHER);
    }
}
