<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use Nette\Utils\Json;
use Nette\Utils\JsonException;
use SpeedPuzzling\Web\Message\ReorderGallery;
use SpeedPuzzling\Web\Value\GalleryResultIds;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The drag order of `my_gallery` (docs/features/galleries.md §4.1 `ReorderGallery`, photo_gallery_order_controller.js):
 * POST JSON `{"order": [resultId, …]}` with the `X-CSRF-Token` header - the full list the page shows. 204, or an error
 * the page answers by putting the tiles back.
 */
final class ReorderGalleryController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/order',
        name: 'gallery_reorder',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'galleryId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $galleryId): Response
    {
        $this->galleryOwnerRequest->ensureEnabled();
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            throw $this->createAccessDeniedException();
        }

        $this->galleryOwnerRequest->checkReorder($request, $owner);

        try {
            $payload = Json::decode($request->getContent(), forceArrays: true);
        } catch (JsonException) {
            throw new BadRequestHttpException();
        }

        if (!is_array($payload) || !is_array($payload['order'] ?? null)) {
            throw new BadRequestHttpException();
        }

        $this->messageBus->dispatch(new ReorderGallery($galleryId, $owner->playerId, GalleryResultIds::from($payload['order'])));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
