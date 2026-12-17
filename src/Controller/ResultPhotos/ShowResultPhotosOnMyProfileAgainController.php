<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPhotos;

use SpeedPuzzling\Web\Message\ShowResultPhotosOnMyProfileAgain;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The member shows a pair/team result they hid on their own profile again (docs/features/result-photos.md "Hide from my profile")
 */
final class ShowResultPhotosOnMyProfileAgainController extends AbstractProfileHiddenResultPhotosController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/fotky-na-mem-profilu/{resultId}/zobrazit',
            'en' => '/en/photos-on-my-profile/{resultId}/show',
            'es' => '/es/photos-on-my-profile/{resultId}/show',
            'ja' => '/ja/photos-on-my-profile/{resultId}/show',
            'fr' => '/fr/photos-on-my-profile/{resultId}/show',
            'de' => '/de/photos-on-my-profile/{resultId}/show',
        ],
        name: 'profile_result_photos_show',
        requirements: ['resultId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(string $resultId, Request $request): Response
    {
        $playerId = $this->assertSignedIn($request);

        $this->messageBus->dispatch(new ShowResultPhotosOnMyProfileAgain($playerId, $resultId));

        return $this->back($playerId, $request);
    }
}
