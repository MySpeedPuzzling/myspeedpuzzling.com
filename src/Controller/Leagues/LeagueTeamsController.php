<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\FormData\LeagueTeamFormData;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\AddLeagueEntrant;
use SpeedPuzzling\Web\Results\LeagueManage\RefusedLeagueEntry;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamRefusals;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamsOverview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's teams (plan v2 LINK `league_teams`): "Needs a look" (conflicts, wrong division, played twice, make-up
 * results to place - each with "Counts for team …"), "Not in the league yet" (organiser-only, from
 * LeagueReader::organiserView(): "Add as a new team", "Add all N as new teams" per division, "Counts for team …"), the
 * entries set by hand with Undo, every team with its division, side, tickets, weeks played, "partner not linked yet",
 * stored links and the links derived on every read (same ticket, same MSP player - each with "Not this team"), "Add a
 * team" and the removed teams (restore). The facts next to the reader's are LeagueTeamsOverview's.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueTeamsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueReader $leagueReader,
        private readonly LeagueTeamsOverview $leagueTeamsOverview,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly LeagueTeamRefusals $refusals,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/tymy',
            'en' => '/en/manage-league/{leagueId}/teams',
            'es' => '/es/manage-league/{leagueId}/teams',
            'ja' => '/ja/manage-league/{leagueId}/teams',
            'fr' => '/fr/manage-league/{leagueId}/teams',
            'de' => '/de/manage-league/{leagueId}/teams',
        ],
        name: 'league_teams',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId, null|RefusedLeagueEntry $refusedEntry = null): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        $error = null;
        $team = ['name' => '', 'divisionId' => '', 'groupId' => '', 'tickets' => ''];

        // A refused entry comes from its own controller (LeagueTeamsEntryLinkController), as a POST too
        if ($refusedEntry === null && $request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('league-teams-' . $leagueId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $team = LeagueTeamFormData::submitted($request);
            $newId = Uuid::uuid7();

            try {
                $this->messageBus->dispatch(new AddLeagueEntrant(
                    entrantId: $newId,
                    leagueId: $leagueId,
                    name: $team['name'],
                    divisionId: $team['divisionId'] !== '' ? $team['divisionId'] : null,
                    groupId: $team['groupId'] !== '' ? $team['groupId'] : null,
                    externalIds: LeagueTeamFormData::tickets($team['tickets']),
                ));
                $this->leagueLiveUpdates->changed($leagueId);
                $this->addFlash('success', $this->translator->trans('league_link.flash.team_added', ['%name%' => trim($team['name'])]));
                $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, 'team-' . $newId->toString());

                return $this->redirectToRoute('league_teams', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused | LeagueExternalIdTaken | LeagueLinkRefused $refused) {
                $error = $this->refusals->message($refused, $leagueId);
            }
        }

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $view = $this->leagueReader->organiserView($leagueId, $playerId);

        $response = $this->render('league_manage/teams.html.twig', [
            'league' => $view,
            'page' => $this->leagueTeamsOverview->of($view, $playerId),
            'team' => $team,
            'error' => $error,
            'refused_entry' => $refusedEntry,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
