<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "More" in the apps (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP11, E-native-feel §9): everything the web
 * header's menus, the moderators' top bar and the footer hold, as one settings-style page - reached from the Profile
 * tab's native bar button, and (since the top bar of Jan 2026-12-02) the menu sheet of its ☰ at /menu. Account deletion, the privacy policy and the terms are one tap away (Apple 5.1.1).
 * A web page, so it changes without a release. Not for search engines.
 */
final class NativeMoreController extends AbstractController
{
    #[Route(
        path: '/native/{_locale}/more',
        name: 'native_more',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    // The same page as the menu sheet of the top bar's ☰ (shells advertising `top-bar`): its own URL, so only that
    // one is a modal in the path configuration (NativePathConfiguration::MENU_SHEET_ROUTES) - older builds open
    // /more pushed as before
    #[Route(
        path: '/native/{_locale}/menu',
        name: 'native_menu',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $response = $this->render('native/more.html.twig', [
            // "1.0.0 (1116)" - the build number lets testers tell builds of one version apart
            'app_version' => PlatformDetector::appVersionWithBuild((string) $request->headers->get('User-Agent', '')),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
