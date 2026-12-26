<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The locale a date and a time of day are written in: the page's own, English as British English - "8 Oct 2026",
 * "8 October 2026", "19:30" (docs/design-system/decisions/icons-colours-words.md). An English "Oct 8, 2026" and
 * "7:30 PM" come from ICU's `en`, which is American. Everything that formats a date for a person asks here.
 *
 * The pages of online events, the displays and the embeds keep what they had until the events of February 2027 are over
 * (docs/TODO.md).
 */
readonly final class DateLocale
{
    private const string AS_BEFORE = '/^(online_|compete_|live_|competition_display|round_stopwatch|series_online_timing|competition_join_invite|(event_|edition_)?analytics_studio|standing_embed|league_embed)/';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public static function of(string $locale): string
    {
        $locale = str_replace('-', '_', $locale);

        return $locale === 'en' ? 'en_GB' : $locale;
    }

    /**
     * The same, but a page that keeps its dates for now keeps the American ones
     */
    public function shown(string $locale): string
    {
        $request = $this->requestStack->getMainRequest();
        $route = $request?->attributes->get('_canonical_route') ?? $request?->attributes->get('_route');

        return is_string($route) && preg_match(self::AS_BEFORE, $route) === 1 ? str_replace('-', '_', $locale) : self::of($locale);
    }
}
