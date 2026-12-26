<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * A freshly launched or redesigned page carries a "New" badge on its links for its first weeks:
 * - `statistics_page_is_new()` - the redesigned statistics page (docs/features/player-statistics.md): account menu,
 *   the profile's Statistics tab, the membership benefit
 * - `insights_page_is_new()` - Insights (docs/features/insights/page.md): account menu, the profile's Insights tab,
 *   the statistics page's cross-link, the membership benefit
 * and `results_have_just_moved()` - the profile's line about the Results page (docs/features/player-results-page.md)
 */
final class NewPageBadgeTwigExtension extends AbstractExtension
{
    public const string NEW_UNTIL = '2027-01-11 00:00:00 UTC';

    /** The profile says for two weeks where the list with its search and filters went; the last day is 10 January */
    public const string RESULTS_MOVED_UNTIL = '2027-01-11 00:00:00 UTC';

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
            new TwigFunction('insights_page_is_new', $this->isNew(...)),
            new TwigFunction('results_have_just_moved', $this->haveResultsJustMoved(...)),
        ];
    }

    public function isNew(): bool
    {
        return $this->clock->now() < new DateTimeImmutable(self::NEW_UNTIL);
    }

    public function haveResultsJustMoved(): bool
    {
        return $this->clock->now() < new DateTimeImmutable(self::RESULTS_MOVED_UNTIL);
    }
}
