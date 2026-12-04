<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "More" in the apps (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP11, E-native-feel §9): everything the web
 * header's menus, the moderators' top bar and the footer hold, as one settings-style page - reached from the Profile
 * tab's native bar button, and (since the top bar of Jan 2026-12-02) the menu sheet of its ☰ at /menu. Account deletion, the privacy policy and the terms are one tap away (Apple 5.1.1).
 * A web page, so it changes without a release. Not for search engines.
 *
 * MOCKUP BRANCH (menu-mockups, never merged): NATIVE_MENU_MOCKUP 1 / 2 renders the ☰ sheet of the menu rework's
 * variants (templates/native/mockup/); /you is variant 2's "You" sheet. /more stays today's page in every variant.
 */
final class NativeMoreController extends AbstractController
{
    public function __construct(
        #[Autowire('%nativeMenuMockup%')]
        private readonly string $menuMockup,
    ) {
    }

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
    // MOCKUP: variant 2's "You" sheet, opened by the player's avatar top left
    #[Route(
        path: '/native/{_locale}/you',
        name: 'native_you',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $route = (string) $request->attributes->get('_route');
        $template = match (true) {
            $route === 'native_you' => 'native/mockup/you.html.twig',
            $route === 'native_menu' && $this->menuMockup === '1' => 'native/mockup/menu_v1.html.twig',
            $route === 'native_menu' && $this->menuMockup === '2' => 'native/mockup/menu_v2.html.twig',
            default => 'native/more.html.twig',
        };

        $response = $this->render($template, [
            // "1.0.0 (1116)" - the build number lets testers tell builds of one version apart
            'app_version' => PlatformDetector::appVersionWithBuild((string) $request->headers->get('User-Agent', '')),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
