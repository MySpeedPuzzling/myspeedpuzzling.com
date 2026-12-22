<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\UnlinkLeagueParticipant;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamRefusals;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Not this team" (UnlinkLeagueParticipant): the participant's link to the team ends as a stored refusal, so neither a ticket nor the same player links the pair again; linking it again lifts it.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueTeamsUnlinkController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly LeagueTeamRefusals $refusals,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/tymy/neni-tento-tym',
            'en' => '/en/manage-league/{leagueId}/teams/not-this-team',
            'es' => '/es/manage-league/{leagueId}/teams/not-this-team',
            'ja' => '/ja/manage-league/{leagueId}/teams/not-this-team',
            'fr' => '/fr/manage-league/{leagueId}/teams/not-this-team',
            'de' => '/de/manage-league/{leagueId}/teams/not-this-team',
        ],
        name: 'league_unlink',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        if ($this->isCsrfTokenValid('league-unlink-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        try {
            $this->messageBus->dispatch(new UnlinkLeagueParticipant(
                leagueId: $leagueId,
                participantId: $request->request->getString('participantId'),
                entrantId: $request->request->getString('entrantId'),
                actingPlayerId: $playerId,
            ));
            $this->leagueLiveUpdates->changed($leagueId);
            $this->addFlash('success', $this->translator->trans('league_link.flash.unlinked'));
            $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, 'team-' . strtolower($request->request->getString('entrantId')));
        } catch (LeagueEntrantNotFound | LeagueLinkRefused $refused) {
            $this->addFlash('danger', $this->refusals->message($refused, $leagueId));
        } catch (CompetitionParticipantNotFound) {
            $this->addFlash('danger', $this->translator->trans('league_link.errors.participant_not_found'));
        }

        return $this->redirectToRoute('league_teams', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
