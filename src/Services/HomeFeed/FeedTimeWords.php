<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeInterface;
use LogicException;
use Psr\Clock\ClockInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The feed's compact words for time (docs/features/home-feed/phase-2-feed.md, D-design 14): "12 min", "2 h", "3 d" in a
 * card's header, so the person's name keeps the room - the same largest-whole-unit rule as `|ago` and
 * assets/relative_time.js, which counts them up with the same catalogue entries (home_feed.when.*). And improvements as
 * "15 s", "1:28", "1:02:05" - a 15-second delta never reads like a clock time.
 */
final readonly class FeedTimeWords
{
    private const array UNITS = [
        'day' => 86400,
        'hour' => 3600,
        'minute' => 60,
        'second' => 1,
    ];

    public function __construct(
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    public function when(DateTimeInterface $at): string
    {
        $elapsed = $this->clock->now()->getTimestamp() - $at->getTimestamp();

        foreach (self::UNITS as $unit => $size) {
            $count = intdiv(max(0, $elapsed), $size);

            if ($count > 0) {
                return $this->translator->trans('home_feed.when.' . $unit, ['%count%' => $count]);
            }
        }

        return $this->translator->trans('home_feed.when.now');
    }

    /**
     * The untouched catalogue entries when() picks from, for relative_time_controller.js
     *
     * @return array{second: string, minute: string, hour: string, day: string, empty: string}
     */
    public function browserMessages(): array
    {
        if (!$this->translator instanceof TranslatorBagInterface) {
            throw new LogicException('The translator does not expose its catalogues.');
        }

        $catalogue = $this->translator->getCatalogue();

        return [
            'second' => $catalogue->get('home_feed.when.second'),
            'minute' => $catalogue->get('home_feed.when.minute'),
            'hour' => $catalogue->get('home_feed.when.hour'),
            'day' => $catalogue->get('home_feed.when.day'),
            'empty' => $catalogue->get('home_feed.when.now'),
        ];
    }

    public function delta(int $seconds): string
    {
        $seconds = abs($seconds);

        if ($seconds < 60) {
            return $this->translator->trans('home_feed.when.delta_seconds', ['%count%' => $seconds]);
        }

        if ($seconds < 3600) {
            return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
        }

        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
