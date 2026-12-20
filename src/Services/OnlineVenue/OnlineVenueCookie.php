<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The online venue's cookies (docs/features/online-competitions/venue.md §3), all HttpOnly, Secure, SameSite=Lax,
 * modelled on the join link's OnlineJoinCookie:
 * - `msp_venue` (NAME) - "coming back": a **guest's** personal-link token (one event), never one of a row linked to an
 *   account. The venue page greets the same browser with its link again - also after the round. Paths: the venue page in
 *   every language (`/hrat/{slug}`, `/en/play/{slug}`, …) and the address without a language `/play/{slug}` - no other
 *   page gets it (the second device's pairing page reads no cookie, venue.md §4). About 60 days.
 * - `msp_venue_wait` (WAIT_NAME) - the waiting browser's secret of a check-in that needs a host (never in a URL: the
 *   host's yes turns it into the personal link). The venue paths only, 1 day.
 * - `msp_venue_device` (DEVICE_NAME) - a random number that counts this browser's check-ins naming partners
 *   (OnlineVenueAttempts::namesPartners()), set by a form that asks for partners and signed by us (`<number>.<signature>`):
 *   one nobody here gave is no device, never a refusal - the next form gives a real one. The venue paths, 1 day.
 * The values are secrets: OnlineTokenRedactor keeps them out of the logs and Sentry on every `online_venue*` route.
 * "Not you?" forgets them (forget() + forgetWait()).
 */
readonly final class OnlineVenueCookie
{
    public const string NAME = 'msp_venue';
    public const string WAIT_NAME = 'msp_venue_wait';
    public const string DEVICE_NAME = 'msp_venue_device';
    // "Send your time" (venue-parts.md §5): the secret that finds this browser's unofficial results again - a guest's
    // only way to see the answer and to change one; the rows keep its hash only (UnofficialResultSenderKey)
    public const string SENDER_NAME = 'msp_unofficial';
    public const int LIFETIME_SECONDS = 60 * 86400;
    public const int WAIT_LIFETIME_SECONDS = 86400;

    /** The languages the venue page is translated into (its route's paths) */
    private const array LOCALES = ['cs', 'en', 'es', 'ja', 'fr', 'de'];

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private string $kernelSecret,
    ) {
    }

    /**
     * The guest's personal-link token this browser keeps - only the shape is checked; the caller looks it up
     */
    public static function read(Request $request): null|string
    {
        return self::token($request, self::NAME);
    }

    public static function readWait(Request $request): null|string
    {
        return self::token($request, self::WAIT_NAME);
    }

    public static function isSetOn(Response $response): bool
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === self::NAME) {
                return true;
            }
        }

        return false;
    }

    public function remember(Response $response, string $slug, string $participantToken): void
    {
        $this->set($response, self::NAME, $participantToken, [...$this->venuePaths($slug), '/play/' . $slug], self::LIFETIME_SECONDS);
    }

    public function rememberWait(Response $response, string $slug, string $waitToken): void
    {
        $this->set($response, self::WAIT_NAME, $waitToken, $this->venuePaths($slug), self::WAIT_LIFETIME_SECONDS);
    }

    /**
     * The number of this browser - null: it has none of ours
     */
    public function deviceKey(Request $request): null|string
    {
        $value = $request->cookies->get(self::DEVICE_NAME);
        $number = is_string($value) ? explode('.', $value, 2)[0] : '';

        return OnlineToken::looksValid($number) && hash_equals($this->signed($number), (string) $value) ? $number : null;
    }

    public function rememberDevice(Response $response, string $slug): void
    {
        $this->set($response, self::DEVICE_NAME, $this->signed(OnlineToken::generate()), $this->venuePaths($slug), self::WAIT_LIFETIME_SECONDS);
    }

    public function senderKey(Request $request): null|string
    {
        return self::token($request, self::SENDER_NAME);
    }

    public function rememberSender(Response $response, string $slug, string $senderKey): void
    {
        $this->set($response, self::SENDER_NAME, $senderKey, $this->venuePaths($slug), self::LIFETIME_SECONDS);
    }

    public function forget(Response $response, string $slug): void
    {
        foreach ([...$this->venuePaths($slug), '/play/' . $slug] as $path) {
            $response->headers->clearCookie(self::NAME, $path, null, true, true, Cookie::SAMESITE_LAX);
        }
    }

    public function forgetWait(Response $response, string $slug): void
    {
        foreach ($this->venuePaths($slug) as $path) {
            $response->headers->clearCookie(self::WAIT_NAME, $path, null, true, true, Cookie::SAMESITE_LAX);
        }
    }

    private function signed(string $number): string
    {
        return $number . '.' . substr(hash_hmac('sha256', 'online-venue-device|' . $number, $this->kernelSecret), 0, 32);
    }

    /**
     * @param list<string> $paths
     */
    private function set(Response $response, string $name, string $value, array $paths, int $lifetime): void
    {
        // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
        $expires = time() + $lifetime;

        foreach ($paths as $path) {
            $response->headers->setCookie(Cookie::create($name, $value)
                ->withExpires($expires)
                ->withPath($path)
                ->withSecure(true)
                ->withHttpOnly(true)
                ->withSameSite(Cookie::SAMESITE_LAX));
        }
    }

    /**
     * @return list<string>
     */
    private function venuePaths(string $slug): array
    {
        return array_map(
            fn (string $locale): string => $this->urlGenerator->generate('online_venue_page', ['slug' => $slug, '_locale' => $locale]),
            self::LOCALES,
        );
    }

    private static function token(Request $request, string $name): null|string
    {
        $value = $request->cookies->get($name);

        return is_string($value) && OnlineToken::looksValid($value) ? $value : null;
    }
}
