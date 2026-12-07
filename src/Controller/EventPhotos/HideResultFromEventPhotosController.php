<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Message\HideResultFromEventPhotos;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The event's team hides a shared finish from its Community photos (docs/features/galleries.md §4.2)
 */
final class HideResultFromEventPhotosController extends AbstractEventResultPhotosVisibilityController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/fotky-eventu/{competitionId}/vysledek/{resultId}/skryt',
            'en' => '/en/event-photos/{competitionId}/result/{resultId}/hide',
            'es' => '/es/event-photos/{competitionId}/result/{resultId}/hide',
            'ja' => '/ja/event-photos/{competitionId}/result/{resultId}/hide',
            'fr' => '/fr/event-photos/{competitionId}/result/{resultId}/hide',
            'de' => '/de/event-photos/{competitionId}/result/{resultId}/hide',
        ],
        name: 'event_result_photos_hide',
        methods: ['POST'],
    )]
    public function __invoke(string $competitionId, string $resultId, Request $request): Response
    {
        $playerId = $this->assertTeam($competitionId, $request);

        $this->messageBus->dispatch(new HideResultFromEventPhotos($competitionId, $playerId, $resultId));

        return $this->back($competitionId, $request);
    }
}
