<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Controller\Native\NativeHistoricalLocationController;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Done in Customize feed: everything is saved already. The apps close the sheet and reload Home under it
 * (/refresh_historical_location, the players/scope precedent); the web goes to Home, which reads the new settings.
 */
final class HomeFeedSettingsDoneController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/settings/done', name: 'hub_feed_settings_done', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        if ($this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        if (PlatformDetector::fromRequest($request)->isNativeApp()) {
            return $this->redirect(NativeHistoricalLocationController::REFRESH, Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('hub', status: Response::HTTP_SEE_OTHER);
    }
}
