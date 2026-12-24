<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\EventSubscriber\AppMetricSubscriber;
use SpeedPuzzling\Web\Services\AppAnalytics\AppLaunch;
use SpeedPuzzling\Web\Services\AppAnalytics\StoreLinks;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\AppLinkSource;
use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One link to "the app" for everywhere (docs/features/activity-analytics.md "Links to the apps"): an iPhone goes to the
 * App Store, an Android phone to Google Play, a computer to the Puzzle Tracker App page. `?from=` says where the link
 * stands (AppLinkSource) - counted here as a click and passed to the store as the campaign. `?store=ios|android` names
 * the store, for a link that says which app it is.
 *
 * An app that is not in its store yet (AppLaunch) leads to the page, the click still counts - it says who waits for it.
 * Before the first app is public, and inside the apps, it always leads to the page, uncounted.
 */
final class GetAppController extends AbstractController
{
    public function __construct(
        private readonly AppLaunch $appLaunch,
        private readonly StoreLinks $storeLinks,
    ) {
    }

    #[Route(path: '/get-app', name: 'get_app', defaults: [UserLocaleListener::SPEAKS_PLAYER_LOCALE => true], methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $device = ClientDevice::fromRequest($request);
        $source = AppLinkSource::fromQuery($request->query->get('from'));
        $storeUrl = null;

        if ($this->appLaunch->firstDay() !== null && $device->platform()->isNativeApp() === false) {
            AppMetricSubscriber::note($request, AppMetric::GetAppClick, $source->value);
            $storeUrl = match ($request->query->get('store')) {
                'ios' => $this->storeLinks->appStore($source),
                'android' => $this->storeLinks->googlePlay($source),
                default => $this->storeLinks->forDevice($device, $source),
            };
        }

        $response = $storeUrl !== null
            ? new RedirectResponse($storeUrl)
            : $this->redirectToRoute('puzzle_tracker_app');

        // The same address answers every device differently, and tomorrow maybe elsewhere
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
