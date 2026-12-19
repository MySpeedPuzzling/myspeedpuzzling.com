<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\FeedChip;
use Symfony\Component\HttpFoundation\Request;

/**
 * The chip a tapped home-screen widget opens Home on (docs/features/mobile-apps/widget.md "The tap's chip"). The apps
 * keep the address a tap opened as Home's own and load it again on every pull to refresh, so it must give way to the chip
 * the player picks afterwards: the address says when the tap was, the session when a chip was last picked, the later one
 * wins. Nothing is used up by a load (the apps may load the page twice), and the tap never changes the saved chip.
 */
readonly final class WidgetTapChip
{
    private const string TAPPED_AT = 'tap';
    private const string SESSION_PICKED_AT = 'home_feed.chip_picked_at';

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function addressParameters(FeedChip $chip): array
    {
        return ['chip' => $chip->value, self::TAPPED_AT => (string) $this->now()];
    }

    public function picked(Request $request): void
    {
        $request->getSession()->set(self::SESSION_PICKED_AT, $this->now());
    }

    /**
     * A chip was picked after the tap this address came from. Never for an address without a tap (the site's own `?chip=`
     * links)
     */
    public function isOver(Request $request): bool
    {
        $tappedAt = $request->query->all()[self::TAPPED_AT] ?? null;

        if (!is_string($tappedAt) || !ctype_digit($tappedAt) || !$request->hasPreviousSession()) {
            return false;
        }

        $pickedAt = $request->getSession()->get(self::SESSION_PICKED_AT);

        return is_int($pickedAt) && $pickedAt >= (int) $tappedAt;
    }

    private function now(): int
    {
        return (int) $this->clock->now()->format('Uv');
    }
}
