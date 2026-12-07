<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Message\ShowResultInEventPhotosAgain;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The event's team shows a finish it hid in its Community photos again (docs/features/galleries.md §4.2)
 */
final class ShowResultInEventPhotosAgainController extends AbstractEventResultPhotosVisibilityController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/fotky-eventu/{competitionId}/vysledek/{resultId}/zobrazit',
            'en' => '/en/event-photos/{competitionId}/result/{resultId}/show',
            'es' => '/es/event-photos/{competitionId}/result/{resultId}/show',
            'ja' => '/ja/event-photos/{competitionId}/result/{resultId}/show',
            'fr' => '/fr/event-photos/{competitionId}/result/{resultId}/show',
            'de' => '/de/event-photos/{competitionId}/result/{resultId}/show',
        ],
        name: 'event_result_photos_unhide',
        methods: ['POST'],
    )]
    public function __invoke(string $competitionId, string $resultId, Request $request): Response
    {
        $playerId = $this->assertTeam($competitionId, $request);

        $this->messageBus->dispatch(new ShowResultInEventPhotosAgain($competitionId, $playerId, $resultId));

        return $this->back($competitionId, $request);
    }
}
