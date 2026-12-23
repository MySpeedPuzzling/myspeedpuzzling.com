<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RemoveLeagueManager;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Remove" beside a league's manager - the home's team only (LEAGUE_EDIT). Their rights end at once, also to the results of
 * the league's nights; what they entered stays.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RemoveLeagueManagerController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/spravci/{playerId}/odebrat',
            'en' => '/en/manage-league/{leagueId}/managers/{playerId}/remove',
            'es' => '/es/manage-league/{leagueId}/managers/{playerId}/remove',
            'ja' => '/ja/manage-league/{leagueId}/managers/{playerId}/remove',
            'fr' => '/fr/manage-league/{leagueId}/managers/{playerId}/remove',
            'de' => '/de/manage-league/{leagueId}/managers/{playerId}/remove',
        ],
        name: 'league_manager_remove',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'playerId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $playerId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);

        if ($this->isCsrfTokenValid('league-manager-remove-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $actingPlayerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($actingPlayerId !== null);

        $this->messageBus->dispatch(new RemoveLeagueManager($leagueId, $playerId, $actingPlayerId));
        $this->addFlash(AddLeagueManagersController::NOTICE_FLASH, ['tone' => 'success', 'title' => $this->translator->trans('league_manage.managers.removed')]);
        $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, AddLeagueManagersController::SECTION);

        return $this->redirectToRoute('league_settings', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
