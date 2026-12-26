<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\GallerySharing;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\PutGalleryViewerBack;
use SpeedPuzzling\Web\Query\GetGalleryViewers;
use SpeedPuzzling\Web\Results\GalleryViewerOverview;
use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Services\PeopleListResponder;
use SpeedPuzzling\Web\Services\PeopleWords;
use SpeedPuzzling\Web\Value\PeopleList;
use SpeedPuzzling\Web\Value\UndoneAt;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Undo in the message after somebody left "Who can see <album>" (docs/features/undo.md).
 */
final class UndoStopSharingGalleryWithController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GetGalleryViewers $getGalleryViewers,
        readonly private MessageBusInterface $messageBus,
        readonly private PeopleWords $words,
        readonly private PeopleListResponder $responder,
        readonly private ClockInterface $clock,
    ) {
    }

    /**
     * @throws GalleryNotFound
     * @throws PlayerNotFound
     */
    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/people/{playerId}/remove/undo',
        name: 'gallery_sharing_remove_undo',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'galleryId' => '[0-9a-fA-F-]{36}', 'playerId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $galleryId, string $playerId): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null || UndoOffer::isFor($request, $owner->playerId) === false) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $this->galleryOwnerRequest->checkWrite($request, $owner);

        try {
            $this->messageBus->dispatch(new PutGalleryViewerBack(
                galleryId: $galleryId,
                ownerId: $owner->playerId,
                viewerId: $playerId,
                addedAt: UndoneAt::tryFrom($request->request->getString('addedAt')) ?? $this->clock->now(),
            ));
        } catch (CanNotBePutBack) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $viewers = $this->getGalleryViewers->of($galleryId, $owner->playerId);
        $person = array_find($viewers, static fn (GalleryViewerOverview $viewer): bool => $viewer->playerId === strtolower($playerId));
        $message = $this->words->backOnList($person === null ? null : $this->words->onList($person->playerName, $person->playerCode, $person->isPrivate));

        if ($this->responder->isAskedFor($request)) {
            return GalleryOwnerRequest::ownersOnly($this->responder->answer(PeopleList::Gallery, $playerId, true, count($viewers), $message));
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('gallery_sharing', ['galleryId' => strtolower($galleryId)], Response::HTTP_SEE_OTHER);
    }
}
