<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Services\OtherPuzzlesWithBarcode;
use SpeedPuzzling\Web\Services\SamePuzzle\SamePuzzleAnswer;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Yes, the same" after a scanned barcode, where a moderator decides: the two puzzles beside each other and "Send"
 * (docs/features/puzzles-needing-improvement.md "Is it the same puzzle?"). A window only - on a page of its own, and when the
 * barcode is not on the other puzzle any more, it is the report of a duplicate.
 */
final class SamePuzzleWindowController extends AbstractController
{
    public function __construct(
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private OtherPuzzlesWithBarcode $otherPuzzlesWithBarcode,
        readonly private SamePuzzleAnswer $samePuzzleAnswer,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}/stejne-puzzle',
            'en' => '/en/puzzle/{puzzleId}/same-puzzle',
            'es' => '/es/puzzle/{puzzleId}/same-puzzle',
            'ja' => '/ja/puzzle/{puzzleId}/same-puzzle',
            'fr' => '/fr/puzzle/{puzzleId}/same-puzzle',
            'de' => '/de/puzzle/{puzzleId}/same-puzzle',
        ],
        name: 'same_puzzle_window',
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        [$ean, $otherId] = [$request->query->getString('ean'), $request->query->getString('other')];

        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        // Joined meanwhile: the window's script goes to a page that is no window
        $onePuzzle = $this->samePuzzleAnswer->onePuzzle($puzzleId, $otherId);

        if ($onePuzzle !== null) {
            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $onePuzzle]);
        }

        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);
        $other = $this->otherPuzzlesWithBarcode->one($puzzleId, $ean, $otherId);

        if ($other === null || $request->headers->get('Turbo-Frame') !== 'modal-frame') {
            return $this->redirectToRoute('puzzle_suggest_change', ['puzzleId' => $puzzleId, 'tab' => 'report', 'ean' => $ean, 'other' => $otherId]);
        }

        return $this->render('puzzle-report/same_puzzle_modal.html.twig', [
            'puzzle' => $this->getPuzzleOverview->byId($puzzleId),
            'other' => $other,
            'code' => $ean,
        ]);
    }
}
