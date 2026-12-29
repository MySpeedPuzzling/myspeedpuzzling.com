<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class PendingProposalsModalController extends AbstractController
{
    public function __construct(
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetPendingPuzzleProposals $getPendingPuzzleProposals,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}/cekajici-navrhy',
            'en' => '/en/puzzle/{puzzleId}/pending-proposals',
            'es' => '/es/puzzle/{puzzleId}/propuestas-pendientes',
            'ja' => '/ja/puzzle/{puzzleId}/pending-proposals',
            'fr' => '/fr/puzzle/{puzzleId}/propositions-en-attente',
            'de' => '/de/puzzle/{puzzleId}/ausstehende-vorschlaege',
        ],
        name: 'puzzle_pending_proposals',
        methods: ['GET'],
    )]
    // Moderation in progress is for signed-in players, like the puzzle page's "Pending proposal" badge that links here
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $puzzleId,
    ): Response {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);

        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        // Who suggested it follows their profile's setting; who decides about it sees everybody
        $proposals = $this->isGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)
            ? $this->getPendingPuzzleProposals->forModerators($puzzleId)
            : $this->getPendingPuzzleProposals->forPuzzle($puzzleId, $this->retrieveLoggedUserProfile->getProfile()?->playerId);

        $templateParams = [
            'puzzle' => $puzzle,
            'proposals' => $proposals,
        ];

        // Turbo Frame request - return frame content only
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('puzzle-report/pending_proposals_modal.html.twig', $templateParams);
        }

        // Non-Turbo request: return full page for progressive enhancement
        return $this->render('puzzle-report/pending_proposals.html.twig', $templateParams);
    }
}
