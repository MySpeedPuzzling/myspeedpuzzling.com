<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Message\RemoveLeagueEntrant;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamRefusals;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Removes a team (RemoveLeagueEntrant): a team with a ticket stays as a removed team (a re-import does not bring it back; restore is one click), one without is deleted - its results stay on the events.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueTeamsRemoveController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly LeagueTeamRefusals $refusals,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/tymy/odebrat',
            'en' => '/en/manage-league/{leagueId}/teams/remove',
            'es' => '/es/manage-league/{leagueId}/teams/remove',
            'ja' => '/ja/manage-league/{leagueId}/teams/remove',
            'fr' => '/fr/manage-league/{leagueId}/teams/remove',
            'de' => '/de/manage-league/{leagueId}/teams/remove',
        ],
        name: 'league_team_remove',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        if ($this->isCsrfTokenValid('league-team-remove-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->messageBus->dispatch(new RemoveLeagueEntrant($request->request->getString('entrantId'), $leagueId));
            $this->leagueLiveUpdates->changed($leagueId);
            $this->addFlash('success', $this->translator->trans('league_link.flash.team_removed'));
        } catch (LeagueEntrantNotFound $refused) {
            $this->addFlash('danger', $this->refusals->message($refused, $leagueId));
        }

        return $this->redirectToRoute('league_teams', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
