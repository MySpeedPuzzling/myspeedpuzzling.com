<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use LogicException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\DateLocale;
use SpeedPuzzling\Web\Services\ResultDateFormatter;
use SpeedPuzzling\Web\Value\DatePrecision;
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
        private ResultDateFormatter $resultDateFormatter,
        private DateLocale $dateLocale,
    ) {
    }

    /**
     * A feed post's one timestamp in its name line (docs/features/home-feed/phase-3-reactions-share.md "The post's
     * footer", Jan 2026-12-09): when the post appeared - "now" / "12 min" / "2 h" under 24 hours (counted up by
     * relative_time_controller.js, `relative`), then the weekday ("Tue") within the week, then a short date ("8 Dec",
     * "8 Dec 2025" in another year). In the page's locale and Twig's display zone, or in `$zone`
     * where the rows are cut by the reader's own days (the bell). `$monthInAnotherYear`: "12/2025" for
     * another year - a tile of the player card has one line for it, and Czech or Japanese month names do not fit.
     *
     * @return array{text: string, relative: bool}
     */
    public function stamp(DateTimeInterface $at, bool $monthInAnotherYear = false, null|DateTimeZone $zone = null): array
    {
        $elapsed = $this->clock->now()->getTimestamp() - $at->getTimestamp();

        if ($elapsed < 86400) {
            return ['text' => $this->when($at), 'relative' => true];
        }

        if ($elapsed < 6 * 86400) {
            $weekday = $this->formatted($at, 'EEE', $zone);

            if ($weekday !== null) {
                return ['text' => $weekday, 'relative' => false];
            }
        }

        $day = $this->resultDateFormatter->format($at, DatePrecision::Day, ResultDateFormatter::STYLE_COMPACT, zone: $zone);

        if ($monthInAnotherYear && $this->formatted($at, 'y', $zone) !== $this->formatted($this->clock->now(), 'y', $zone)) {
            return ['text' => $this->formatted($at, 'yM', $zone) ?? $day, 'relative' => false];
        }

        return ['text' => $day, 'relative' => false];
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

    private function formatted(DateTimeInterface $at, string $skeleton, null|DateTimeZone $zone): null|string
    {
        $zone ??= new DateTimeZone(ResultDateFormatter::DISPLAY_TIMEZONE);
        $locale = $this->dateLocale->shown($this->translator->getLocale());
        $pattern = new IntlDatePatternGenerator($locale)->getBestPattern($skeleton);
        $formatted = new IntlDateFormatter($locale, IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, $zone, IntlDateFormatter::GREGORIAN, is_string($pattern) && $pattern !== '' ? $pattern : $skeleton)
            ->format(DateTimeImmutable::createFromInterface($at)->setTimezone($zone));

        return is_string($formatted) && $formatted !== '' ? $formatted : null;
    }
}
