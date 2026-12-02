<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Value\NativeAuthCallback;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The last hop of the apps' social sign-in in the system browser: the redirect that closes the sign-in sheet and hands
 * the token or the failure code to the app - through the claimed https callback or the custom scheme, whichever the
 * shell asked for at the start (NativeAuthCallback; docs/features/mobile-apps/social-sign-in.md). Every exit of the
 * flow goes through here, so an https flow never answers with the custom scheme (an `.https` session would not catch it).
 */
final readonly class NativeAuthAppRedirect
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param array<string, string> $query
     */
    public function to(NativeAuthCallback $callback, array $query): Response
    {
        $url = $callback->url(
            $query,
            $this->urlGenerator->generate('native_auth_callback', [], UrlGeneratorInterface::ABSOLUTE_URL),
        );

        // 303: Apple's callback is a POST; the app's callback is fetched with a GET either way
        $response = new RedirectResponse($url, Response::HTTP_SEE_OTHER);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
