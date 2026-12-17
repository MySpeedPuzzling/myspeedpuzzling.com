<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPhotos;

use SpeedPuzzling\Web\Message\HideResultPhotosFromMyProfile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The member hides a pair/team result another player added from their own profile (docs/features/result-photos.md "Hide from my profile")
 */
final class HideResultPhotosFromMyProfileController extends AbstractProfileHiddenResultPhotosController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/fotky-na-mem-profilu/{resultId}/skryt',
            'en' => '/en/photos-on-my-profile/{resultId}/hide',
            'es' => '/es/photos-on-my-profile/{resultId}/hide',
            'ja' => '/ja/photos-on-my-profile/{resultId}/hide',
            'fr' => '/fr/photos-on-my-profile/{resultId}/hide',
            'de' => '/de/photos-on-my-profile/{resultId}/hide',
        ],
        name: 'profile_result_photos_hide',
        requirements: ['resultId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(string $resultId, Request $request): Response
    {
        $playerId = $this->assertSignedIn($request);

        $this->messageBus->dispatch(new HideResultPhotosFromMyProfile($playerId, $resultId));

        return $this->back($playerId, $request);
    }
}
