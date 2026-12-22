<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineModeration;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\Lounge\LoungeModerationView;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The live part of the moderation page (venue-parts.md §4 "Moderation") - the same lists, alone, for the page's script
 * to swap (online_moderation_controller.js) on the hosts' signal and every 20 s. Same rights as the page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineModerationListController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly LoungeModerationView $loungeModerationView,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/moderace/seznam',
            'en' => '/en/online-competitions/{competitionId}/moderation/list',
            'es' => '/es/online-competitions/{competitionId}/moderation/list',
            'ja' => '/ja/online-competitions/{competitionId}/moderation/list',
            'fr' => '/fr/online-competitions/{competitionId}/moderation/list',
            'de' => '/de/online-competitions/{competitionId}/moderation/list',
        ],
        name: 'online_moderation_list',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $response = $this->render('online_moderation/_lists.html.twig', [
            'competition' => $competition,
            'view' => $this->loungeModerationView->of(
                $competitionId,
                OnlineModerationController::query($request, 'day'),
                OnlineModerationController::query($request, 'round'),
                $this->retrieveLoggedUserProfile->getProfile()?->playerId,
            ),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
