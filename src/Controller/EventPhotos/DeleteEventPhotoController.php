<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Message\DeleteEventPhoto;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Removes an event photo (docs/features/galleries.md §4.2) - a POST with the page's token, back to the page it came from:
 * - Official: the event's team (the team's token); anybody else not found;
 * - Community (E3): its uploader (their own token - uploadTokenId(); DeleteEventPhotoHandler keeps the row as evidence
 *   while a report about it waits); anybody else not found.
 * Every request with event photos off: not found.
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
        $photo = $this->eventPhotoRepository->get($photoId);
        $competitionId = $photo->competition->id->toString();
        $official = $photo->kind === EventPhotoKind::Official;
        $playerId = $official ? $this->assertTeam($competitionId, $request) : $this->assertSignedIn($competitionId, $request);

        $this->messageBus->dispatch(new DeleteEventPhoto($photoId, $playerId));

        return $this->back($competitionId, $request, $official ? 'official' : 'community');
    }
}
