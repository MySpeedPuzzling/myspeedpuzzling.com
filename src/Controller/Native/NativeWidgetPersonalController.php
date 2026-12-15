<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Security\NativeWidgetUser;
use SpeedPuzzling\Web\Services\Native\NativeWidgetPersonal;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' personal home-screen widgets (docs/features/mobile-apps/widget.md "Personal widget", "My puzzling"): the
 * player's month, year and streak, level, MSP Rating and the newest results of the puzzlers they follow. Only with the widget token the app's
 * signed-in page handed over (`native_widget` firewall, NativeWidgetTokenAuthenticator) - no session, no cookie, never
 * cached by anybody. Not localized, not for search engines (robots.txt disallows /native/).
 */
final class NativeWidgetPersonalController extends AbstractController
{
    public function __construct(
        readonly private NativeWidgetPersonal $widgetPersonal,
    ) {
    }

    #[Route(
        path: '/native/widget/me_v1.json',
        name: 'native_widget_personal',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        $user = $this->getUser();

        $response = $user instanceof NativeWidgetUser
            ? new JsonResponse($this->widgetPersonal->payload($user))
            : new JsonResponse(['error' => 'invalid_token'], Response::HTTP_UNAUTHORIZED);

        $response->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
