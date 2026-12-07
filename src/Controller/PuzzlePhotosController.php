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
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Photos from players" of one puzzle (docs/features/result-photos.md "As built: phase 3"), one URL for two answers:
 * - asked by the puzzle page's lazy frame (`Turbo-Frame: result-photos-strip`): the strip's miniatures - the page drew
 *   its heading and its slot already, from the summary (its URL carries the summary's stamp, `?v=`);
 * - opened as a page ("See all"): every photo as a grid, paged, noindex (the photos are the players', the puzzle page
 *   is what search engines get).
 * Both are the puzzle page's own gates: a secret puzzle answers 404 to everybody but its organisers, and the photos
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
        try {
            $this->secretPuzzleAccess->assertVisible($puzzleId);

            // PuzzleNotFound is a 404
            $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        } catch (NotFoundHttpException $exception) {
            if ($request->headers->get('Turbo-Frame') !== SharedResultPhotosPage::STRIP_FRAME_ID) {
                throw $exception;
            }

            // Gone since the page was drawn: an empty frame, never Turbo's "Content missing" in the strip
            $response = new Response('<turbo-frame id="' . SharedResultPhotosPage::STRIP_FRAME_ID . '"></turbo-frame>', Response::HTTP_NOT_FOUND);
            $response->setVary('Turbo-Frame', false);

            return $response;
        }
        $summary = $this->getSharedResultPhotos->summaryOfPuzzle($puzzle->puzzleId);

        if ($request->headers->get('Turbo-Frame') === SharedResultPhotosPage::STRIP_FRAME_ID) {
            $response = $this->render('result_photos/_strip_frame.html.twig', [
                'groups' => SharedResultPhotoGroup::group($this->getSharedResultPhotos->ofPuzzle($puzzle->puzzleId, SharedResultPhotosPage::STRIP_LIMIT)),
                'summary' => $summary,
                'see_all_url' => $this->generateUrl('puzzle_photos', ['puzzleId' => $puzzle->puzzleId]),
                'show_player' => true,
            ]);
        } else {
            $page = SharedResultPhotosPage::fromRequest($request->query->get('page'), $summary->count);

            $response = $this->render('result_photos/grid.html.twig', [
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

        // Same URL, two bodies: a cache must never hand the frame to a full-page visit or the other way round
        $response->setVary('Turbo-Frame', false);

        return $response;
    }
}
