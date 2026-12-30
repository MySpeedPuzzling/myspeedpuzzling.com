<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\Native\NativeSideMenu;
use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' menu that lies under the page (docs/features/mobile-apps/side-menu.md). Its web view stays loaded behind the
 * page, so it has a layout of its own that takes nothing meant for the page in front.
 */
final class NativeSideMenuController extends AbstractController
{
    #[Route(
        path: '/native/{_locale}/side-menu',
        name: 'native_side_menu',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $userAgent = (string) $request->headers->get('User-Agent', '');

        $response = $this->render('native/side_menu.html.twig', [
            'app_version' => PlatformDetector::appVersionWithBuild($userAgent),
            'is_lifted' => NativeSideMenu::isLiftedIn($userAgent),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
