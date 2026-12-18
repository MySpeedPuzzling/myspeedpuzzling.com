<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\UnofficialResults;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\AddUnofficialResult;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultDispatcher;
use SpeedPuzzling\Web\Value\UnofficialResultInput;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The results desk's "Add an unofficial result" (venue-parts.md §5): somebody from the list or names typed, accepted at
 * once. A plain form POST answered by a 303 back to the desk's section with a flash - never a 200.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddUnofficialResultController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly UnofficialResultDispatcher $dispatcher,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/manage-round-results/{roundId}/unofficial/add',
        name: 'results_desk_unofficial_add',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $roundId): Response
    {
        $round = $this->roundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $back = $this->generateUrl('results_desk', ['roundId' => $round->id->toString()]) . '#unofficial-results';

        if ($profile === null || $this->isCsrfTokenValid('unofficial_results_' . $round->id->toString(), (string) $request->request->get('_token')) === false) {
            $this->addFlash('danger', $this->translator->trans('unofficial_results.desk.expired'));

            return new RedirectResponse($back, Response::HTTP_SEE_OTHER);
        }

        $input = UnofficialResultInput::fromPost($request->request);
        $participantId = $request->request->get('participant_id');
        $participantId = is_string($participantId) && Uuid::isValid($participantId) ? $participantId : null;

        $refusal = $this->dispatcher->dispatch(new AddUnofficialResult(
            resultId: Uuid::uuid7()->toString(),
            competitionId: $competitionId,
            roundId: $round->id->toString(),
            hostPlayerId: $profile->playerId,
            participantId: $participantId,
            names: $input->names,
            seconds: $input->seconds,
            piecesPlaced: $input->piecesPlaced,
            missingPieces: $input->missingPieces,
            note: $input->note,
        ));

        if ($refusal !== null) {
            $this->addFlash('danger', $this->translator->trans($refusal->translationKey()));
        } else {
            $this->addFlash('success', $this->translator->trans('unofficial_results.desk.added'));
        }

        return new RedirectResponse($back, Response::HTTP_SEE_OTHER);
    }
}
