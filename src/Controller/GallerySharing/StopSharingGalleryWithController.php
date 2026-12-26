<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\GallerySharing;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\GalleryViewer;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\StopSharingGalleryWith;
use SpeedPuzzling\Web\Query\GetGalleryViewers;
use SpeedPuzzling\Web\Results\GalleryViewerOverview;
use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Services\PeopleListResponder;
use SpeedPuzzling\Web\Services\PeopleWhoComeBack;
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
 * Remove on "Who can see <album>" (docs/features/galleries.md §6.2) - taking visibility away is never locked.
 * At once, with Undo (docs/features/undo.md).
 */
final class StopSharingGalleryWithController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private MessageBusInterface $messageBus,
        readonly private GetGalleryViewers $getGalleryViewers,
        readonly private PeopleWhoComeBack $peopleWhoComeBack,
        readonly private PeopleWords $words,
        readonly private PeopleListResponder $responder,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/people/{playerId}/remove',
        name: 'gallery_sharing_remove',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'galleryId' => '[0-9a-fA-F-]{36}', 'playerId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $galleryId, string $playerId): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $this->galleryOwnerRequest->checkWrite($request, $owner);

        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $viewers = $this->getGalleryViewers->of($galleryId, $owner->playerId);
        $person = array_find($viewers, static fn (GalleryViewerOverview $viewer): bool => $viewer->playerId === strtolower($playerId));

        $this->messageBus->dispatch(new StopSharingGalleryWith($galleryId, $owner->playerId, $playerId));

        $message = $this->words->leftList($person === null ? null : $this->words->onList($person->playerName, $person->playerCode, $person->isPrivate));
        $undo = $person?->addedAt === null || $this->peopleWhoComeBack->toGallery($owner->playerId, $person->playerId) === false
            ? null
            : new UndoOffer(
                $this->generateUrl('gallery_sharing_remove_undo', ['galleryId' => strtolower($galleryId), 'playerId' => $person->playerId]),
                $owner->playerId,
                [
                    '_token' => $request->request->getString('_token'),
                    'addedAt' => $person->addedAt->format(UndoneAt::FORMAT),
                ],
            );

        // At the limit the page had no form to add anybody: it is opened again, now there is room
        if ($this->responder->isAskedFor($request) && count($viewers) < GalleryViewer::MAX_PER_GALLERY) {
            return GalleryOwnerRequest::ownersOnly(
                $this->responder->answer(PeopleList::Gallery, $playerId, false, count($viewers) - ($person === null ? 0 : 1), $message, $undo),
            );
        }

        $undo === null ? $this->addFlash('success', $message) : $this->addFlash(UndoOffer::FLASH, $undo->flash($message));

        return $this->redirectToRoute('gallery_sharing', ['galleryId' => strtolower($galleryId)], Response::HTTP_SEE_OTHER);
    }
}
