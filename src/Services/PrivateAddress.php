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
 * and puts its address into no other link. Told by the route, never by the template, so a new page with a `{token}` is
 * covered the day it is written; PrivateAddressCanaryTest asks about every new name in an address. (What Google Analytics
 * hears of all the other pages does not hang on these lists: assets/analytics_address.js lets through only what it knows.)
 */
final readonly class PrivateAddress
{
    /**
     * The same in the query: a mailed account link, the signature of an e-mail's unsubscribe link (UriSigner), a gift
     * voucher (its QR code), what a report of a gallery shows to prove the reporter was let in, the online venue QR
     * code's door key (`k`, VenueDoorKeys - the address answers with a redirect at once, this is the second net)
     */
    public const array QUERY_PARAMETERS = ['token', 'hash', '_hash', 'code', 'proof', 'k'];

    public function __construct(
        private RequestStack $requestStack,
        private RouterInterface $router,
    ) {
    }

    /** `{token}`, `{claimToken}` and whatever token comes next */
    public static function isSecretVariable(string $name): bool
    {
        return str_ends_with(strtolower($name), 'token');
    }

    public function isPrivate(): bool
    {
        // The page asked for, also when an error page is drawn instead of it
        $request = $this->requestStack->getMainRequest();

        return $request !== null && (
            self::hasSecretParameter($request->query->all())
            || self::hasSecretVariable($request->attributes->all('_route_params'))
            || $this->leadsBackToOne($request)
        );
    }

    /**
     * Sign in, create an account - and back to the private page: its address is a part of this one (`?return=`). Read from
     * the form too, whose answer may come without it in the address
     */
    private function leadsBackToOne(Request $request): bool
    {
        foreach ([$request->query->all(), $request->request->all()] as $parameters) {
            $return = $parameters['return'] ?? null;
            $address = is_string($return) ? parse_url(ReturnUrl::tryFrom($return)->path ?? '') : false;

            if ($address === false) {
                continue;
            }

            parse_str($address['query'] ?? '', $query);

            if (self::hasSecretParameter($query) || self::hasSecretVariable($this->match($address['path'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<mixed> what the router says of the page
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
     * @param array<mixed> $query
     */
    private static function hasSecretParameter(array $query): bool
    {
        return array_any(self::QUERY_PARAMETERS, static fn (string $name): bool => ($query[$name] ?? '') !== '');
    }

    /**
     * @param array<mixed> $route
     */
    private static function hasSecretVariable(array $route): bool
    {
        return array_any($route, static fn (mixed $value, int|string $name): bool => self::isSecretVariable((string) $name) && is_string($value) && $value !== '');
    }
}
