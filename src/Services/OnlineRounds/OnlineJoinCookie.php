<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Saved in this browser" of the join link (docs/features/online-competitions/join-link.md §3.4): after a join the
 * browser keeps the joiner's personal link token, so the join page shows their link again and a second round joins the
 * same participant (JoinOnlineRound::$knownParticipantToken). HttpOnly, Secure, SameSite=Lax, about 60 days, and scoped to
 * the join page's path of this one event - set for the page's path in every language, so a switch of language keeps
 * it, and never sent anywhere else. The value is a personal link's token: OnlineTokenRedactor keeps it out of the logs
 * and Sentry. "Not you?" forgets it.
 */
readonly final class OnlineJoinCookie
{
    public const string NAME = 'msp_join';
    public const int LIFETIME_SECONDS = 60 * 86400;

    /** The languages the join page is translated into (its route's paths) */
    private const array LOCALES = ['cs', 'en', 'es', 'ja', 'fr', 'de'];

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function read(Request $request): null|string
    {
        $value = $request->cookies->get(self::NAME);

        return is_string($value) && OnlineToken::looksValid($value) ? $value : null;
    }

    public function remember(Response $response, string $joinToken, string $participantToken): void
    {
        // Real time: the browser expires the cookie on its own clock
        // @phpstan-ignore clock.systemTime (cookie expiry: the browser judges it on its own real clock)
        $expires = time() + self::LIFETIME_SECONDS;

        foreach ($this->paths($joinToken) as $path) {
            $response->headers->setCookie(Cookie::create(self::NAME, $participantToken)
                ->withExpires($expires)
                ->withPath($path)
                ->withSecure(true)
                ->withHttpOnly(true)
                ->withSameSite(Cookie::SAMESITE_LAX));
        }
    }

    public function forget(Response $response, string $joinToken): void
    {
        foreach ($this->paths($joinToken) as $path) {
            $response->headers->clearCookie(self::NAME, $path, null, true, true, Cookie::SAMESITE_LAX);
        }
    }

    /**
     * @return list<string>
     */
    private function paths(string $joinToken): array
    {
        return array_map(
            fn (string $locale): string => $this->urlGenerator->generate('online_join_page', ['token' => $joinToken, '_locale' => $locale]),
            self::LOCALES,
        );
    }
}
