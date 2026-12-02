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
 * tab's native bar button. Account deletion, the privacy policy and the terms are one tap away (Apple 5.1.1).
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
    public function __invoke(Request $request): Response
    {
        $response = $this->render('native/more.html.twig', [
            'app_version' => PlatformDetector::appVersion((string) $request->headers->get('User-Agent', '')),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
