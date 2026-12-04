<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Start over" on a league roster's preview: the kept table and choices are removed at once (they would expire anyway).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueRosterDiscardController extends AbstractController
{
    public function __construct(
        private readonly ParticipantImportStash $stash,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/manage-league/{leagueId}/roster/{token}/discard',
            'en' => '/en/manage-league/{leagueId}/roster/{token}/discard',
            'es' => '/es/manage-league/{leagueId}/roster/{token}/discard',
            'ja' => '/ja/manage-league/{leagueId}/roster/{token}/discard',
            'fr' => '/fr/manage-league/{leagueId}/roster/{token}/discard',
            'de' => '/de/manage-league/{leagueId}/roster/{token}/discard',
        ],
        name: 'league_roster_discard',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}', 'token' => LeagueRosterPreviewController::TOKEN_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $token): Response
    {
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);

        if ($this->isCsrfTokenValid(LeagueRosterPreviewController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->stash->discard($token, ParticipantImportStash::leagueScope($leagueId));
        }

        return $this->redirectToRoute('league_roster_import', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
    }
}
