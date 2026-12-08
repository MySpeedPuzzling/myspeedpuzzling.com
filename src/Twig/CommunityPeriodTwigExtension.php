<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use DateTimeImmutable;
use IntlDateFormatter;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\CommunityPeriod;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `community_period_window(period, period_start)` - the window of a Community period in words
 * (docs/features/home-feed/phase-1-community.md): "in the last 7 days", "in the last 30 days", "in November",
 * "since 2019", "so far". The start comes from the stored row (community_period_stats.period_start); without one, Last
 * month falls back to the closed month by the app's clock.
 *
 * A plain, unescaped string on purpose: it is printed with autoescape or handed to `trans` as a parameter, and either
 * escapes it exactly once ("jusqu'ici" must not reach a screen reader as "jusqu&#039;ici").
 */
final class CommunityPeriodTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private TranslatorInterface $translator,
        readonly private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('community_period_window', $this->window(...)),
        ];
    }

    public function window(CommunityPeriod $period, null|DateTimeImmutable $periodStart = null): string
    {
        return match ($period) {
            CommunityPeriod::LastMonth => $this->translator->trans('players.period.window.last_month', [
                '%month%' => $this->monthName($periodStart ?? $this->lastMonthStart()),
            ]),
            CommunityPeriod::AllTime => $periodStart === null
                ? $this->translator->trans('players.period.window.all_time_empty')
                : $this->translator->trans('players.period.window.all_time', ['%year%' => $periodStart->format('Y')]),
            default => $this->translator->trans('players.period.window.' . $period->value),
        };
    }

    private function lastMonthStart(): DateTimeImmutable
    {
        $now = $this->clock->now();

        return CommunityPeriod::LastMonth->window($now)['start'] ?? $now;
    }

    /**
     * The stand-alone month name ("November", "listopad") in the page's locale, of the stored date as it is.
     */
    private function monthName(DateTimeImmutable $date): string
    {
        $formatter = new IntlDateFormatter(
            $this->translator->getLocale(),
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            $date->getTimezone(),
            IntlDateFormatter::GREGORIAN,
            'LLLL',
        );

        $formatted = $formatter->format($date);

        return is_string($formatted) ? $formatted : $date->format('F');
    }
}
