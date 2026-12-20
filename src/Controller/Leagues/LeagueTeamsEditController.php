<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\LeagueEntrantTicket;
use SpeedPuzzling\Web\Exceptions\LeagueExternalIdTaken;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\FormData\LeagueTeamFormData;
use SpeedPuzzling\Web\Message\EditLeagueEntrant;
use SpeedPuzzling\Web\Query\GetLeagueTeamLinks;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantTicketRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueTeamLink;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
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
 * One team (plan v2 LINK): its name, division, side and tickets (the whole list - EditLeagueEntrant), its stored links
 * with "Not this team", "Same team as …" (merge into another team) and Remove. A division change that would put one
 * person on two teams of a division is refused with their names (422).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueTeamsEditController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueEntrantRepository $leagueEntrantRepository,
        private readonly LeagueEntrantTicketRepository $leagueEntrantTicketRepository,
        private readonly LeagueDivisionRepository $leagueDivisionRepository,
        private readonly LeagueGroupRepository $leagueGroupRepository,
        private readonly GetLeagueTeamLinks $getLeagueTeamLinks,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly LeagueTeamRefusals $refusals,
        private readonly TranslatorInterface $translator,
        private readonly LeagueTeamsOverview $leagueTeamsOverview,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/tymy/{entrantId}',
            'en' => '/en/manage-league/{leagueId}/teams/{entrantId}',
            'es' => '/es/manage-league/{leagueId}/teams/{entrantId}',
            'ja' => '/ja/manage-league/{leagueId}/teams/{entrantId}',
            'fr' => '/fr/manage-league/{leagueId}/teams/{entrantId}',
            'de' => '/de/manage-league/{leagueId}/teams/{entrantId}',
        ],
        name: 'league_team_edit',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'entrantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $entrantId): Response
    {
        $leagueId = strtolower($leagueId);
        $entrantId = strtolower($entrantId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);

        $league = $this->leagueRepository->get($leagueId);

        // A team of another league: LeagueEntrantNotFound is a 404
        $entrant = $this->leagueEntrantRepository->getOfLeague($league, $entrantId);

        $tickets = array_map(static fn (LeagueEntrantTicket $ticket): string => $ticket->externalId, $this->leagueEntrantTicketRepository->ofEntrant($entrant));

        $team = [
            'name' => $entrant->name,
            'divisionId' => $entrant->division?->id->toString() ?? '',
            'groupId' => $entrant->group?->id->toString() ?? '',
            'tickets' => implode("\n", $tickets),
        ];
        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('league-team-edit-' . $entrantId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $team = LeagueTeamFormData::submitted($request);

            try {
                $this->messageBus->dispatch(new EditLeagueEntrant(
                    entrantId: $entrantId,
                    leagueId: $leagueId,
                    name: $team['name'],
                    divisionId: $team['divisionId'] !== '' ? $team['divisionId'] : null,
                    groupId: $team['groupId'] !== '' ? $team['groupId'] : null,
                    externalIds: LeagueTeamFormData::tickets($team['tickets']),
                ));
                $this->leagueLiveUpdates->changed($leagueId);
                $this->addFlash('success', $this->translator->trans('league_link.flash.team_saved'));
                $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, 'team-' . $entrantId);

                return $this->redirectToRoute('league_teams', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused | LeagueExternalIdTaken | LeagueLinkRefused $refused) {
                $error = $this->refusals->message($refused, $leagueId);
            }
        }

        $others = [];
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        foreach ($this->leagueEntrantRepository->ofLeague($league) as $other) {
            if ($other->id->equals($entrant->id) === false && $other->isRemoved() === false) {
                $others[$other->id->toString()] = $other->name;
            }
        }

        $response = $this->render('league_manage/teams_team.html.twig', [
            'league' => $league,
            'entrant' => $entrant,
            'team' => $team,
            'divisions' => $this->leagueDivisionRepository->ofLeague($league),
            'sides' => $this->leagueGroupRepository->ofLeague($league),
            // A participant of an event the viewer may not COMPETITION_EDIT is shown without a name or event - the
            // teams page's rule
            'links' => $this->leagueTeamsOverview->maskLinks(
                array_values(array_filter($this->getLeagueTeamLinks->ofLeague($leagueId), static fn (LeagueTeamLink $link): bool => $link->entrantId === $entrantId)),
                $playerId,
            ),
            'others' => $others,
            'error' => $error,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
