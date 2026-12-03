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
 *
 * `/native/after-sign-in` hops to the refresh only as the tail of a Turbo form submission (the sign-in sheet's password,
 * code, social or sign-up form: Turbo's form fetch asks for `text/vnd.turbo-stream.html` and keeps that header through
 * the redirects). Loaded any other way it is the page itself - a WebView navigation (cold boot, a reload) or a Turbo
 * visit - and a refresh there reloads the very page that answered "refresh": Hotwire Android looped on it ~20 times a
 * second (the e-mailed sign-in link, which opens as a page and not in the sheet, rc-walk 2026-12-03). Such a load goes
 * to the Profile tab's start URL instead (the profile, or the sign-in gate for a guest), which never comes back here.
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
            $response = self::endsTurboFormSubmission($request)
                ? $this->redirect(self::REFRESH)
                : $this->redirectToRoute('native_tab', ['tab' => 'profile']);
        } else {
            $response = new Response('<!DOCTYPE html><html><head><meta name="robots" content="noindex"></head><body></body></html>');
        }

        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * A path that means something only to the apps' sign-in sheet - never a page to land on after the e-mailed link
     * (LoginLinkSuccessHandler::linkReturnUrl()).
     */
    public static function isNativeOnlyPath(string $returnPath): bool
    {
        $path = parse_url(rawurldecode($returnPath), PHP_URL_PATH);

        return in_array(is_string($path) ? rtrim($path, '/') : null, [self::AFTER_SIGN_IN, self::RECEDE, self::RESUME, self::REFRESH], true);
    }

    /**
     * The request is the end of the redirect chain of a Turbo form submission (Turbo asks a form POST for streams; a
     * WebView navigation or a Turbo visit does not).
     */
    private static function endsTurboFormSubmission(Request $request): bool
    {
        return in_array('text/vnd.turbo-stream.html', $request->getAcceptableContentTypes(), true);
    }
}
