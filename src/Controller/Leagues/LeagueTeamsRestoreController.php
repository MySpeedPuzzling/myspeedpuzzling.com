<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\RestoreLeagueEntrant;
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
 * Brings a removed team back (RestoreLeagueEntrant) - refused when one of its people now plays for another team of its division.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueTeamsRestoreController extends AbstractController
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
            'cs' => '/sprava-ligy/{leagueId}/tymy/obnovit',
            'en' => '/en/manage-league/{leagueId}/teams/restore',
            'es' => '/es/manage-league/{leagueId}/teams/restore',
            'ja' => '/ja/manage-league/{leagueId}/teams/restore',
            'fr' => '/fr/manage-league/{leagueId}/teams/restore',
            'de' => '/de/manage-league/{leagueId}/teams/restore',
        ],
        name: 'league_team_restore',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        if ($this->isCsrfTokenValid('league-team-restore-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->messageBus->dispatch(new RestoreLeagueEntrant($request->request->getString('entrantId'), $leagueId));
            $this->leagueLiveUpdates->changed($leagueId);
            $this->addFlash('success', $this->translator->trans('league_link.flash.team_restored'));
            $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, 'team-' . strtolower($request->request->getString('entrantId')));
        } catch (LeagueEntrantNotFound | LeagueLinkRefused $refused) {
            $this->addFlash('danger', $this->refusals->message($refused, $leagueId));
        }

        return $this->redirectToRoute('league_teams', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
