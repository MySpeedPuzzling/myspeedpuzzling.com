<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Attribute\OnlyInNativeApp;
use SpeedPuzzling\Web\Message\SwitchOnPushCategory;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Allow" on the soft ask after a saved time (push/_soft_ask.html.twig, moment `result_saved`): the sheet promised "we'll
 * tell you when a puzzler you follow adds a time", a category that is off by default - so the yes switches it on, unless
 * the player turned it off themselves (a stored false), the other switches untouched
 * (docs/features/mobile-apps/push-notifications.md "Asking for permission"). Posted by native_push_controller.js after
 * the OS said granted, with the `push_device` CSRF token of the page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
#[OnlyInNativeApp(bridgeComponent: 'push')]
final class SwitchOnFollowedPushController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CsrfTokenManagerInterface $csrfTokenManager,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/native/push/followed-on',
        name: 'native_push_followed_on',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        if ($this->csrfTokenManager->isTokenValid(new CsrfToken(RegisterPushDeviceController::CSRF_TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', ''))) === false) {
            return new JsonResponse(['error' => 'invalid_csrf_token'], Response::HTTP_FORBIDDEN);
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return new JsonResponse(['error' => 'no_profile'], Response::HTTP_FORBIDDEN);
        }

        $this->messageBus->dispatch(new SwitchOnPushCategory($player->playerId, PushCategory::Followed));

        $response = new JsonResponse(['followed' => true]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
