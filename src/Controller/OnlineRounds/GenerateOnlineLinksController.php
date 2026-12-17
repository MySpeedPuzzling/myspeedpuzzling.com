<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueWeeksController;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotUsed;
use SpeedPuzzling\Web\Message\GenerateOnlineTokens;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Create the missing links" on the personal links page (docs/features/online-competitions/README.md §5.4):
 * GenerateOnlineTokens - a personal link for everybody going who has none (somebody added in a way that gives no link
 * by itself, e.g. a new person typed in at the results desk); the partners of a join-link pair/team stay on their
 * captain's link (OnlineJoinLinkPartner). The links page itself only reads - opening it never gives a link. The forms'
 * stateless CSRF token; back to the links page, 303.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class GenerateOnlineLinksController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/odkazy/vytvorit-chybejici',
            'en' => '/en/online-competitions/{competitionId}/links/create-missing',
            'es' => '/es/online-competitions/{competitionId}/links/create-missing',
            'ja' => '/ja/online-competitions/{competitionId}/links/create-missing',
            'fr' => '/fr/online-competitions/{competitionId}/links/create-missing',
            'de' => '/de/online-competitions/{competitionId}/links/create-missing',
        ],
        name: 'online_links_generate',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $competitionId = $this->competitionRepository->get($competitionId)->id->toString();

        if ($this->isCsrfTokenValid(RegenerateOnlineLinkController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            $this->addFlash('danger', $this->translator->trans('online_rounds.links.flash.expired'));
        } else {
            try {
                $given = $this->messageBus->dispatch(new GenerateOnlineTokens($competitionId))->last(HandledStamp::class)?->getResult();

                $this->addFlash('success', $this->translator->trans('online_rounds.links.flash.created_missing', [
                    '%count%' => is_int($given) ? $given : 0,
                ]));
                $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, 'online-links-title');
            } catch (OnlineTimingNotUsed) {
                $this->addFlash('warning', $this->translator->trans('online_rounds.links.flash.not_used'));
            }
        }

        return $this->redirectToRoute('online_links', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
    }
}
