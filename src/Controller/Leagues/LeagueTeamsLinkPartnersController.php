<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueEntrantNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\LinkLeaguePartners;
use SpeedPuzzling\Web\Results\LeagueManage\LinkedLeaguePartners;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueTeamRefusals;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Link N partners to their teams" and a single partner's "Link" / "Link as a substitute" on the teams page
 * (LinkLeaguePartners): the form names the people as `partners[]` = "participant id:team id", so only those the
 * organiser saw are linked - and only while they still belong there.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueTeamsLinkPartnersController extends AbstractController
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
            'cs' => '/sprava-ligy/{leagueId}/tymy/propojit-spoluhrace',
            'en' => '/en/manage-league/{leagueId}/teams/link-partners',
            'es' => '/es/manage-league/{leagueId}/teams/link-partners',
            'ja' => '/ja/manage-league/{leagueId}/teams/link-partners',
            'fr' => '/fr/manage-league/{leagueId}/teams/link-partners',
            'de' => '/de/manage-league/{leagueId}/teams/link-partners',
        ],
        name: 'league_link_partners',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        if ($this->isCsrfTokenValid('league-link-partners-' . $leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $chosen = [];

        foreach ($request->request->all('partners') as $pair) {
            [$participantId, $entrantId] = explode(':', is_string($pair) ? $pair : '', 2) + ['', ''];
            $chosen[] = ['participantId' => $participantId, 'entrantId' => $entrantId];
        }

        try {
            $result = $this->messageBus->dispatch(new LinkLeaguePartners(
                leagueId: $leagueId,
                actingPlayerId: $this->retrieveLoggedUserProfile->getProfile()?->playerId,
                chosen: $chosen,
                substitute: $request->request->getBoolean('substitute'),
            ))->last(HandledStamp::class)?->getResult();
            assert($result instanceof LinkedLeaguePartners);

            if ($result->linked === []) {
                $this->addFlash('info', $this->translator->trans('league_link.partners.flash_none'));
            } else {
                $this->leagueLiveUpdates->changed($leagueId);
                $this->addFlash('success', $this->translator->trans('league_link.partners.flash', ['%count%' => count($result->linked)]));
            }
        } catch (LeagueEntrantNotFound | LeagueLinkRefused $refused) {
            $this->addFlash('danger', $this->refusals->message($refused, $leagueId));
        } catch (CompetitionParticipantNotFound) {
            $this->addFlash('danger', $this->translator->trans('league_link.errors.participant_not_found'));
        }

        return $this->redirectToRoute('league_teams', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
