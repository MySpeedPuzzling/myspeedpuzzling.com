<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\UnofficialResults;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RemoveUnofficialResult;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A host removes an unofficial result on the results desk (venue-parts.md §5) - its photo goes too; 303 back
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RemoveUnofficialResultController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/manage-round-results/{roundId}/unofficial/{resultId}/remove',
        name: 'results_desk_unofficial_remove',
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
        $back = $this->generateUrl('results_desk', ['roundId' => $round->id->toString()]) . '#unofficial-results';

        if ($this->isCsrfTokenValid('unofficial_results_' . $round->id->toString(), (string) $request->request->get('_token')) === false) {
            $this->addFlash('danger', $this->translator->trans('unofficial_results.desk.expired'));

            return new RedirectResponse($back, Response::HTTP_SEE_OTHER);
        }

        $this->messageBus->dispatch(new RemoveUnofficialResult($resultId, $competitionId, $round->id->toString()));
        $this->addFlash('success', $this->translator->trans('unofficial_results.desk.removed'));

        return new RedirectResponse($back, Response::HTTP_SEE_OTHER);
    }
}
