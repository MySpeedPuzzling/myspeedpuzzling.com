<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `santa_hat()` - whether the header's logo wears a Santa hat (Jan 2026-12-24, "temporarily"): it comes off by itself
 * after 6 January 2027. Then this class, `_santa-hat.scss`, `santa-hat.svg` and the two lines in base.html.twig can go.
 */
final class SantaHatTwigExtension extends AbstractExtension
{
    public const string UNTIL = '2027-01-07 00:00:00';
    private const string FROM = '2026-12-24 00:00:00';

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
            new TwigFunction('santa_hat', $this->isOn(...)),
        ];
    }

    public function isOn(): bool
    {
        $utc = new DateTimeZone('UTC');
        $now = $this->clock->now();

        return $now >= new DateTimeImmutable(self::FROM, $utc) && $now < new DateTimeImmutable(self::UNTIL, $utc);
    }
}
