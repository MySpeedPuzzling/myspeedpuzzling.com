<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\HomeFeed\WidgetTapChip;
use SpeedPuzzling\Web\Services\Native\NativeWidgetPersonal;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\FeedChip;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where a tap on the apps' home-screen widget lands (docs/features/mobile-apps/widget.md): the shells open this
 * locale-free URL in the Community tab, and it redirects once to the live activity feed in the player's language - the
 * page of the widget's "Just solved". The destination can change without a release, like the tab start URLs.
 * A personal widget adds `?show=me|following` (widget.md "Personal widget"), "My puzzling" also the period it showed:
 * `?show=me&period=month|year`.
 */
final class NativeWidgetOpenController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ClockInterface $clock,
        readonly private WidgetTapChip $widgetTapChip,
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
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $locale = NativeTabController::localeFor($profile, $request);

        // `?show=`: what the tapped widget showed (Android's personal widget, widget.md "Personal widget") - the player's
        // statistics for "My stats" (opened in the Me tab), Home's feed of the followed for "Puzzlers I follow"; a guest
        // of "My stats" and the community widget get the live feed
        $url = match (true) {
            $profile !== null && $request->query->get('show') === 'me' => $this->generateUrl('player_statistics', [
                '_locale' => $locale,
                'playerId' => $profile->playerId,
                ...$this->period($request, $profile),
            ]),
            // On the Following chip, whatever chip the player left Home on (Puzzlers I follow, both apps - 2026-12-19),
            // until they pick another one
            $profile !== null && $request->query->get('show') === 'following' => $this->generateUrl('hub', ['_locale' => $locale, ...$this->widgetTapChip->addressParameters(FeedChip::Following)]),
            // Signed out it starts Home over too (NativePathConfiguration): a guest's Home, where they sign in
            $request->query->get('show') === 'following' => $this->generateUrl('native_welcome', ['_locale' => $locale]),
            default => $this->generateUrl('recent_activity', ['_locale' => $locale]),
        };

        // One redirect straight to the final page (Hotwire Native iOS 1.3.1 #274 reloads redirect chains)
        $response = new RedirectResponse($url);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * `?period=month|year` - the running month or year of "My puzzling", in the player's time zone like the widget's own
     * numbers (NativeWidgetStats). Anything else or none: the page without a period, as "My stats" opens it.
     *
     * @return array<string, int>
     */
    private function period(Request $request, PlayerProfile $profile): array
    {
        $now = $this->clock->now();
        $here = $now->setTimezone(NativeWidgetPersonal::zone($profile->timezone));

        // Already the next month where the player is and not yet in UTC: the page knows no month the server's clock has
        // not reached (PlayerStatisticsController) - for those hours it opens the one that is ending
        if ($here->format('Y-m') > $now->format('Y-m')) {
            $here = $now;
        }

        return match ($request->query->all()['period'] ?? null) {
            'month' => ['year' => (int) $here->format('Y'), 'month' => (int) $here->format('n')],
            'year' => ['year' => (int) $here->format('Y')],
            default => [],
        };
    }
}
