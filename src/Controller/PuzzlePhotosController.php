<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Results\SharedResultPhotoGroup;
use SpeedPuzzling\Web\Value\SharedResultPhotosPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Photos from players" of one puzzle (docs/features/result-photos.md "As built: phase 3"): every photo as a grid,
 * paged, noindex (the photos are the players', the puzzle page is what search engines get), opened from the "N player
 * photos" link under the puzzle's box. The puzzle page's own gates: a secret puzzle answers 404 to everybody but its organisers, and the photos
 * themselves are GetSharedResultPhotos' (shown to others, nobody blocked, nothing to verify).
 */
final class PuzzlePhotosController extends AbstractController
{
    public function __construct(
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetSharedResultPhotos $getSharedResultPhotos,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}/fotky',
            'en' => '/en/puzzle/{puzzleId}/photos',
            'es' => '/es/puzzle/{puzzleId}/fotos',
            'ja' => '/ja/パズル/{puzzleId}/写真',
            'fr' => '/fr/puzzle/{puzzleId}/photos',
            'de' => '/de/puzzle/{puzzleId}/fotos',
        ],
        name: 'puzzle_photos',
        methods: ['GET'],
    )]
    public function __invoke(string $puzzleId, Request $request): Response
    {
        $this->secretPuzzleAccess->assertVisible($puzzleId);

        // PuzzleNotFound is a 404
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        $summary = $this->getSharedResultPhotos->summaryOfPuzzle($puzzle->puzzleId);
        $page = SharedResultPhotosPage::fromRequest($request->query->get('page'), $summary->count);

        return $this->render('result_photos/grid.html.twig', [
            'kind' => 'puzzle',
            'puzzle' => $puzzle,
            'player' => null,
            'summary' => $summary,
            'page' => $page,
            'groups' => $summary->hasAny()
                ? SharedResultPhotoGroup::group($this->getSharedResultPhotos->ofPuzzle($puzzle->puzzleId, SharedResultPhotosPage::PAGE_SIZE, $page->offset()))
                : [],
        ]);
    }
}
