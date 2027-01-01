<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\ReadersClock;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `readers_zone()` - the time zone a clock time is printed in for whoever reads the page: `sentAt|date('H:i', readers_zone())`.
 * Without it Twig prints Prague's clock for everybody. Never for the day of a result: that is a day, not a moment.
 */
final class ReadersClockTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private ReadersClock $readersClock,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('readers_zone', $this->readersClock->zone(...)),
        ];
    }
}
