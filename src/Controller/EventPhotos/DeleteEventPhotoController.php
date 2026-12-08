<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Message\DeleteEventPhoto;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The event's team removes one of its Official photos (docs/features/galleries.md §4.2) - a POST with the page's token,
 * back to the page it came from. Anybody else (and every request with event photos off): not found.
 */
final class DeleteEventPhotoController extends AbstractEventResultPhotosVisibilityController
{
    public function __construct(
        readonly private EventPhotoRepository $eventPhotoRepository,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/fotky-eventu/fotka/{photoId}/smazat',
            'en' => '/en/event-photos/photo/{photoId}/delete',
            'es' => '/es/event-photos/photo/{photoId}/delete',
            'ja' => '/ja/event-photos/photo/{photoId}/delete',
            'fr' => '/fr/event-photos/photo/{photoId}/delete',
            'de' => '/de/event-photos/photo/{photoId}/delete',
        ],
        name: 'event_photo_delete',
        requirements: ['photoId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(string $photoId, Request $request): Response
    {
        $this->assertEnabled();
        $competitionId = $this->eventPhotoRepository->get($photoId)->competition->id->toString();
        $playerId = $this->assertTeam($competitionId, $request);

        $this->messageBus->dispatch(new DeleteEventPhoto($photoId, $playerId));

        return $this->back($competitionId, $request, 'official');
    }
}
