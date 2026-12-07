<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An event's Photos page by the event's id (docs/features/galleries.md §6.3): where an organiser's tool knows the id
 * only - the ⋯ menu, the page editor's hint - leads to the page at its address (302, `?view=` kept). The page itself
 * decides who may open it.
 */
final class EventPhotosByIdController extends AbstractController
{
    public function __construct(
        readonly private GetCompetitionEvents $getCompetitionEvents,
        readonly private EventPhotosFeature $eventPhotosFeature,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/fotky-eventu/{competitionId}',
            'en' => '/en/event-photos/{competitionId}',
            'es' => '/es/event-photos/{competitionId}',
            'ja' => '/ja/event-photos/{competitionId}',
            'fr' => '/fr/event-photos/{competitionId}',
            'de' => '/de/event-photos/{competitionId}',
        ],
        name: 'event_photos_by_id',
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId, Request $request): Response
    {
        if ($this->eventPhotosFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }

        $reference = $this->getCompetitionEvents->referenceById($competitionId);
        $view = $request->query->getString('view');
        $query = in_array($view, ['official', 'community'], true) ? ['view' => $view] : [];

        return match ($reference->routeName()) {
            'event_detail' => $this->redirectToRoute('event_photos', ['slug' => (string) $reference->slug, ...$query]),
            'edition_detail' => $this->redirectToRoute('edition_photos', [
                'seriesSlug' => (string) $reference->seriesSlug,
                'editionSlug' => (string) $reference->slug,
                ...$query,
            ]),
            default => throw $this->createNotFoundException(),
        };
    }
}
