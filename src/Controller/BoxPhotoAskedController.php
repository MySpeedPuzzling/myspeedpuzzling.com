<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\ResultPhotos\ResultBoxPhoto;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Whether the add/edit-time form asks for a photo of the chosen puzzle's box (box_photo_controller.js, docs/features/
 * result-photos.md "The photo of the box"). A secret puzzle, one that does not exist and one with a picture of its box
 * all answer the same `{"ask": false}`. Changes nothing.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class BoxPhotoAskedController extends AbstractController
{
    public function __construct(
        readonly private ResultBoxPhoto $resultBoxPhoto,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle/{puzzleId}/box-photo-asked',
        name: 'box_photo_asked',
        methods: ['GET'],
    )]
    public function __invoke(string $puzzleId): JsonResponse
    {
        return new JsonResponse(['ask' => $this->resultBoxPhoto->isAskedFor($puzzleId)], headers: ['Cache-Control' => 'private, no-store']);
    }
}
