<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component\Players;

use DateTimeImmutable;
use Locale;
use MessageFormatter;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetCommunityFacts;
use SpeedPuzzling\Web\Query\GetUpcomingEventsCount;
use SpeedPuzzling\Web\Results\CommunityFacts;
use SpeedPuzzling\Web\Value\CommunityPeriod;
use SpeedPuzzling\Web\Value\CommunityScope;
use SpeedPuzzling\Web\Value\PlainNumber;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The Community page's fact cards (docs/features/home-feed/phase-1-community.md): the world or one country, a panel
 * per period - every panel is in the page, the period switch (players_tabs_controller.js on the page's period
 * wrapper) only shows another one. Renders nothing until the community stats cron computed the scope's periods.
 *
 * Two statements: the facts (scope + world), the upcoming events.
 */
#[AsTwigComponent]
final class Facts
{
    public CommunityScope $scope;

    public CommunityPeriod $period = CommunityPeriod::Month;

    private null|CommunityFacts $facts = null;

    public function __construct(
        readonly private GetCommunityFacts $getCommunityFacts,
        readonly private GetUpcomingEventsCount $getUpcomingEventsCount,
        readonly private ClockInterface $clock,
    ) {
        $this->scope = CommunityScope::world();
    }

    public function getFacts(): CommunityFacts
    {
        return $this->facts ??= $this->getCommunityFacts->forScope($this->scope);
    }

    /**
     * @return list<CommunityPeriod>
     */
    public function getPeriods(): array
    {
        return CommunityPeriod::cases();
    }

    /**
     * The closed month's first day by the app's clock - the switch's label only until the cron stored the window.
     */
    public function getLastMonthStart(): DateTimeImmutable
    {
        return CommunityPeriod::LastMonth->window($this->clock->now())['start'] ?? $this->clock->now();
    }

    public function getUpcomingEvents(): int
    {
        return $this->getUpcomingEventsCount->forScope($this->scope);
    }

    /**
     * A big number shortened for a card: 13.6M, 515K (in the page's locale); below ten thousand the whole number. A
     * leading part of three digits drops its decimal ("515 tis.", not "514,8 tis."), so the value fits a 320 px card.
     */
    public function compactNumber(int $number): string
    {
        if ($number < 10_000) {
            return PlainNumber::format($number);
        }

        $locale = Locale::getDefault();
        $formatted = MessageFormatter::formatMessage($locale, '{0, number, ::compact-short .#}', [$number]);

        // Three or more digits before the decimal ("514,8 tis.", "1361.2万"): whole units only
        if (is_string($formatted) && preg_match('/\d{3}[.,]\d/u', $formatted) === 1) {
            $formatted = MessageFormatter::formatMessage($locale, '{0, number, ::compact-short precision-integer}', [$number]);
        }

        return is_string($formatted) ? $formatted : PlainNumber::format($number);
    }
}
