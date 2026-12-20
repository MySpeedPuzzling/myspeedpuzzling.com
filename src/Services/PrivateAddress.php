<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * Does the address of the page carry a secret (.claude/rules/frontend.md "Private addresses")? Whoever has it opens the page - a
 * personal competition link, a claim link, a password reset. base.html.twig asks: such a page loads no Google Analytics
 * (it reports the address) and puts its address into no other link. Told by the route, never by the template, so a new
 * page with a `{token}` is covered the day it is written; a secret under a new name fails PrivateAddressCanaryTest.
 */
final readonly class PrivateAddress
{
    /** Route variables that are a secret */
    public const array ROUTE_VARIABLES = ['token', 'claimToken'];

    /** The same in the query: a mailed account link, the signature of an e-mail's unsubscribe link (UriSigner) */
    public const array QUERY_PARAMETERS = ['token', 'hash', '_hash'];

    /**
     * No analytics either, but Turbo comes and goes as everywhere:
     * - the previews of an organiser's import: the token is the id of the uploaded file and opens for the event's signed-in
     *   organisers only, and their forms end on another page with a message a second load would lose
     * - the OAuth2 credentials: shown once, the token is used up by that - a second load would lose them
     */
    public const array TURBO_ROUTES = ['participant_import_preview', 'league_roster_preview', 'ranking_import_preview', 'claim_oauth2_credentials'];

    public function __construct(
        private RequestStack $requestStack,
        private RouterInterface $router,
    ) {
    }

    public function isPrivate(): bool
    {
        // The page asked for, also when an error page is drawn instead of it
        $request = $this->requestStack->getMainRequest();

        if ($request === null) {
            return false;
        }

        foreach (self::QUERY_PARAMETERS as $name) {
            if ($request->query->has($name)) {
                return true;
            }
        }

        return self::carriesToken($request->attributes->all('_route_params')) || $this->tokenPageToReturnTo($request) !== null;
    }

    /**
     * Google Analytics stays loaded in a Turbo document and reports every later address, so dropping it from the page is
     * not enough: a Turbo visit to or from such a page would still tell it (on the way back). True: the visit across is a
     * full page load (the tracked <meta> of base.html.twig) - among these pages Turbo works as everywhere
     */
    public function needsOwnDocument(): bool
    {
        $request = $this->requestStack->getMainRequest();

        if ($request === null) {
            return false;
        }

        if (self::carriesToken($request->attributes->all('_route_params'))) {
            return !self::keepsTurbo($request->attributes->all());
        }

        $returnTo = $this->tokenPageToReturnTo($request);

        return $returnTo !== null && !self::keepsTurbo($returnTo);
    }

    /**
     * Sign in, create an account - and back to the private page: its address is a part of this one (`?return=`). Read from
     * the form too, whose answer may come without it in the address
     *
     * @return null|array<mixed> what the router says of the page
     */
    private function tokenPageToReturnTo(Request $request): null|array
    {
        foreach ([$request->query->all(), $request->request->all()] as $parameters) {
            $return = $parameters['return'] ?? null;
            $path = is_string($return) ? parse_url(ReturnUrl::tryFrom($return)->path ?? '', PHP_URL_PATH) : null;

            if (!is_string($path) || $path === '') {
                continue;
            }

            $route = $this->match($path);

            if (self::carriesToken($route)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * @return array<mixed>
     */
    private function match(string $path): array
    {
        // As the page it is, whatever this request's method; the context is handed back as it was
        $context = $this->router->getContext();
        $method = $context->getMethod();
        $context->setMethod('GET');

        try {
            return $this->router->match($path);
        } catch (\Throwable) {
            return [];
        } finally {
            $context->setMethod($method);
        }
    }

    /**
     * @param array<mixed> $parameters
     */
    private static function carriesToken(array $parameters): bool
    {
        foreach (self::ROUTE_VARIABLES as $name) {
            if (is_string($parameters[$name] ?? null) && $parameters[$name] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $route
     */
    private static function keepsTurbo(array $route): bool
    {
        return in_array($route['_canonical_route'] ?? $route['_route'] ?? null, self::TURBO_ROUTES, true);
    }
}
