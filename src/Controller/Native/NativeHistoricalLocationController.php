<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Hotwire Native's "historical location" URLs (the turbo-rails convention, built into both shells since 1.2): a visit
 * proposed to one of them never renders - the app acts on its own stack instead:
 *  - recede: dismiss the modal, then pop the visible screen;
 *  - resume: dismiss the modal, nothing else;
 *  - refresh: dismiss the modal, then reload the screen under it.
 *
 * The sign-in gates and the guest welcome page send `?return=/native/after-sign-in` to /login and /register, which
 * redirects to /refresh_historical_location: after signing in the modal closes and the tab reloads itself - the gate then
 * redirects to the real page (docs/features/mobile-apps/README.md). Never the historical URL itself in a query string:
 * both shells match path rules against the whole URL, so `/login?return=/refresh_historical_location` would be taken for
 * the refresh and the sign-in modal would never open. A form submission reaches the app only through a 200 answer (Turbo
 * proposes the redirected URL), so the apps get an empty page here; a browser that somehow lands here goes home.
 */
final class NativeHistoricalLocationController extends AbstractController
{
    public const string RECEDE = '/recede_historical_location';

    public const string RESUME = '/resume_historical_location';

    public const string REFRESH = '/refresh_historical_location';

    public const string AFTER_SIGN_IN = '/native/after-sign-in';

    #[Route(path: self::AFTER_SIGN_IN, name: 'native_after_sign_in', defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true], methods: ['GET'])]
    #[Route(path: self::RECEDE, name: 'native_recede_historical_location', defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true], methods: ['GET'])]
    #[Route(path: self::RESUME, name: 'native_resume_historical_location', defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true], methods: ['GET'])]
    #[Route(path: self::REFRESH, name: 'native_refresh_historical_location', defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true], methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        if (PlatformDetector::fromRequest($request)->isNativeApp() === false) {
            $response = $this->redirectToRoute('homepage');
        } elseif ($request->getPathInfo() === self::AFTER_SIGN_IN) {
            $response = $this->redirect(self::REFRESH);
        } else {
            $response = new Response('<!DOCTYPE html><html><head><meta name="robots" content="noindex"></head><body></body></html>');
        }

        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
