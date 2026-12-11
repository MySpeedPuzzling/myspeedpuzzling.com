<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `statistics_page_is_new()` - the redesigned statistics page (docs/features/player-statistics.md) carries a "New" badge
 * on its links (account menu, the profile's Statistics tab, the membership benefit) for its first month
 */
final class StatisticsPageTwigExtension extends AbstractExtension
{
    public const string NEW_UNTIL = '2027-01-11 00:00:00 UTC';

    public function __construct(
        readonly private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('statistics_page_is_new', $this->isNew(...)),
        ];
    }

    public function isNew(): bool
    {
        return $this->clock->now() < new DateTimeImmutable(self::NEW_UNTIL);
    }
}
