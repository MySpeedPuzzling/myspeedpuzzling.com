<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where a tap on the apps' home-screen widget lands (docs/features/mobile-apps/widget.md): the shells open this
 * locale-free URL in the Community tab, and it redirects once to the live activity feed in the player's language - the
 * page of the widget's "Just solved". The destination can change without a release, like the tab start URLs.
 */
final class NativeWidgetOpenController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/native/widget/open',
        name: 'native_widget_open',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): RedirectResponse
    {
        $locale = NativeTabController::localeFor($this->retrieveLoggedUserProfile->getProfile(), $request);

        // One redirect straight to the final page (Hotwire Native iOS 1.3.1 #274 reloads redirect chains)
        $response = new RedirectResponse($this->generateUrl('recent_activity', ['_locale' => $locale]));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
