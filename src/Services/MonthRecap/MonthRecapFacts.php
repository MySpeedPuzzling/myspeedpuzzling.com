<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MonthRecap;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use SpeedPuzzling\Web\Results\MonthRecap;
use SpeedPuzzling\Web\Results\MonthRecapSolve;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\DateLocale;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PlainNumber;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Everything a month's pictures can say, in the player's language (docs/features/month-recap.md): assets/result_picture/
 * carousel.js draws these texts as they are and knows no language itself. Nobody but the player is named, and no place in a
 * ranking is told.
 *
 * @phpstan-type Stat array{name: string, value: string, label: string, line: string}
 * @phpstan-type Picture array{small: string, large: string, ratio: null|float, solve: int}
 */
readonly final class MonthRecapFacts
{
    /** As many pictures as a phone keeps in its memory without trouble; the busiest month so far had 107 puzzles */
    private const int MAX_PICTURES = 120;

    /** Fewer puzzles than this are a short story: no page of best moments */
    private const int MIN_SOLVES_FOR_MOMENTS = 4;

    private const int MAX_MOMENTS = 4;

    public function __construct(
        private MonthRecapPictures $pictures,
        private PuzzlingTimeFormatter $timeFormatter,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array{
     *     month: string, title: string, word: string, player: string, address: null|string, private: bool,
     *     solves: list<array{puzzle: string, brand: null|string, pieces: string, seconds: null|int, pace: null|float, day: null|int}>,
     *     covers: list<Picture>, photos: list<Picture>,
     *     calendar: array{offset: int, days: int, weekdays: list<string>},
     *     stats: array<string, Stat>,
     *     moments: list<array{big: string, text: string, solve: int, time: bool}>,
     *     words: array<string, string>, receipt: array<string, string>, post: string,
     * }
     */
    public function of(MonthRecap $recap, PlayerProfile $player, string $locale): array
    {
        $stats = $this->statsOf($recap, $locale);
        $name = PlayerDisplayName::of($player->playerName, $player->code);
        $next = self::monthName($recap->month->modify('+1 month'), $locale);
        $title = self::titleOf($recap->month, $locale);
        $covers = [];
        $photos = [];

        foreach ($recap->solves as $index => $solve) {
            if ($solve->image !== null) {
                $covers[] = ['path' => $solve->image, 'ratio' => $solve->imageRatio, 'solve' => $index];
            }

            foreach ($solve->photos as $photo) {
                $photos[] = ['path' => $photo, 'ratio' => null, 'solve' => $index];
            }
        }

        return [
            'month' => self::capital(self::monthName($recap->month, $locale)),
            'title' => $title,
            'word' => mb_strtoupper(self::monthName($recap->month, $locale)),
            'player' => $name,
            // Drawn only together with the name (engine.js, addressOf())
            'address' => ProfileLinkUrl::path($player->code),
            'private' => $player->isPrivateProfile,
            'solves' => array_map(fn (MonthRecapSolve $solve): array => [
                'puzzle' => $solve->puzzle,
                'brand' => $solve->brand,
                'pieces' => $this->pieces($solve->pieces, $locale),
                'seconds' => $solve->seconds,
                // Seconds a piece: which one "fought back" is the script's to say, among the pictures that came
                'pace' => $solve->seconds === null ? null : round($solve->seconds / max(1, $solve->pieces), 3),
                'day' => $solve->day,
            ], $recap->solves),
            'covers' => $this->picturesOf($covers, $player->playerId),
            'photos' => $this->picturesOf($photos, $player->playerId),
            'calendar' => self::calendarOf($recap->month, $locale),
            'stats' => $stats,
            'moments' => $this->momentsOf($recap, $stats, $locale),
            'words' => [
                'inPuzzles' => $this->text('in_puzzles'),
                'numbers' => $this->text('numbers'),
                'moments' => $this->text('moments'),
                'favourite' => $this->text('favourite'),
                'mine' => $this->text('mine'),
                'tough' => $this->text('tough'),
                'next' => $this->text('next', ['%month%' => $next, '%month_capital%' => self::capital($next)]),
            ],
            'receipt' => [
                'title' => $this->text('receipt.title'),
                'puzzler' => $this->text('receipt.puzzler', ['%name%' => $name]),
                'puzzles' => $this->text('receipt.puzzles'),
                'pieces' => $this->text('receipt.pieces'),
                'refunds' => $this->text('receipt.refunds'),
                'thanks' => $this->text('receipt.thanks'),
            ],
            'post' => $this->text('post', ['%title%' => $title, '%puzzles%' => $stats['puzzles']['line'], '%pieces%' => $stats['pieces']['line']]),
        ];
    }

    /**
     * At most MAX_PICTURES, in the month's order: first every different picture, then - while there is room - the same puzzle
     * again on its other days
     *
     * @param list<array{path: string, ratio: null|float, solve: int}> $pictures
     * @return list<Picture>
     */
    private function picturesOf(array $pictures, string $playerId): array
    {
        $first = [];
        $again = [];

        foreach ($pictures as $position => $picture) {
            if (isset($first[$picture['path']])) {
                $again[] = $position;
            } else {
                $first[$picture['path']] = $position;
            }
        }

        $kept = array_slice([...array_values($first), ...$again], 0, self::MAX_PICTURES);
        sort($kept);

        return array_map(fn (int $position): array => [
            ...$this->pictures->addressesOf($pictures[$position]['path'], $playerId),
            'ratio' => $pictures[$position]['ratio'],
            'solve' => $pictures[$position]['solve'],
        ], $kept);
    }

    /**
     * The card on Home and the profile: the nicest true thing of the month in a line, and the pictures its letters are cut
     * out of
     *
     * @return array{line: string, word: string, covers: list<string>, colours: null|string}
     */
    public function cardOf(MonthRecap $recap, PlayerProfile $player, string $locale, int $letters): array
    {
        $stats = $this->statsOf($recap, $locale);
        $images = [];

        foreach ($recap->solves as $solve) {
            if ($solve->image !== null) {
                $images[$solve->image] = $solve->image;
            }
        }

        $images = array_slice(array_values($images), 0, $letters);

        return [
            'line' => implode(', ', [$stats['puzzles']['line'], ($stats['bests'] ?? $stats['pieces'])['line']]),
            'word' => mb_strtoupper(self::monthName($recap->month, $locale)),
            'covers' => $images,
            'colours' => $images !== [] ? $this->pictures->addressesOf($images[0], $player->playerId)['small'] : null,
        ];
    }

    /**
     * "December" the way the month stands alone ("prosinec", never "prosince"), in the language's own capital or small letter
     */
    public static function monthName(DateTimeImmutable $month, string $locale): string
    {
        return self::date($month, $locale, 'LLLL');
    }

    public static function titleOf(DateTimeImmutable $month, string $locale): string
    {
        return self::capital(self::date($month, $locale, (string) new IntlDatePatternGenerator(DateLocale::of($locale))->getBestPattern('yLLLL')));
    }

    /**
     * Only what there is to tell: a number that would be 0 (or a streak of one day) is left out
     *
     * @return array{puzzles: Stat, pieces: Stat, hours?: Stat, days?: Stat, streak?: Stat, firsts?: Stat, bests?: Stat, fastest?: Stat, biggest?: Stat, busiest?: Stat, brands?: Stat, people?: Stat, relax?: Stat}
     */
    private function statsOf(MonthRecap $recap, string $locale): array
    {
        $count = static fn (callable $rule): int => count(array_filter($recap->solves, $rule));
        $puzzles = count($recap->solves);
        $days = self::daysOf($recap);
        $fastest = self::fastest500($recap);
        $stats = [
            'puzzles' => $this->counted('puzzles', $puzzles, $locale, $this->text('stat.puzzles.line', ['%count%' => $puzzles, '%number%' => PlainNumber::format($puzzles, $locale)])),
            'pieces' => $this->counted('pieces', $recap->pieces, $locale, $this->pieces($recap->pieces, $locale)),
        ];

        if ($recap->seconds >= 60) {
            $duration = $this->duration($recap->seconds, $locale);
            $stats['hours'] = $this->stat('hours', $duration, 1, $duration);
        }

        if ($days !== []) {
            $stats['days'] = $this->counted('days', count($days), $locale);
        }

        $streak = self::longestStreak(array_keys($days));

        if ($streak > 1) {
            $stats['streak'] = $this->counted('streak', $streak, $locale);
        }

        foreach (
            [
                'firsts' => $count(static fn (MonthRecapSolve $solve): bool => $solve->firstTry),
                'bests' => $count(static fn (MonthRecapSolve $solve): bool => $solve->personalBest),
            ] as $key => $number
        ) {
            if ($number > 0) {
                $stats[$key] = $this->counted($key, $number, $locale);
            }
        }

        if ($fastest !== null) {
            $stats['fastest'] = $this->stat('fastest', $this->timeFormatter->plainTime((int) $recap->solves[$fastest]->seconds), 1);
        }

        if ($puzzles > 0) {
            $stats['biggest'] = $this->counted('biggest', max(array_map(static fn (MonthRecapSolve $solve): int => $solve->pieces, $recap->solves)), $locale);
        }

        foreach (
            [
                'busiest' => [$days !== [] ? max(array_map(count(...), $days)) : 0, 2],
                'brands' => [$recap->brands, 2],
                'people' => [$count(static fn (MonthRecapSolve $solve): bool => $solve->solo === false), 1],
                'relax' => [$count(static fn (MonthRecapSolve $solve): bool => $solve->withoutClock), 1],
            ] as $key => [$number, $atLeast]
        ) {
            if ($number >= $atLeast) {
                $stats[$key] = $this->counted($key, $number, $locale);
            }
        }

        return $stats;
    }

    /**
     * Up to four, each about a puzzle of its own where there is one
     *
     * @param array<string, Stat> $stats
     * @return list<array{big: string, text: string, solve: int, time: bool}>
     */
    private function momentsOf(MonthRecap $recap, array $stats, string $locale): array
    {
        if (count($recap->solves) < self::MIN_SOLVES_FOR_MOMENTS) {
            return [];
        }

        $moments = [];
        $used = [];
        $add = function (string $big, callable $text, null|int $solve, bool $time = false) use (&$moments, &$used): void {
            if ($solve !== null && count($moments) < self::MAX_MOMENTS) {
                $used[] = $solve;
                $moments[] = ['big' => $big, 'text' => $text($solve), 'solve' => $solve, 'time' => $time];
            }
        };
        // Beside the moment stands its picture: one not shown yet, if the month has any
        $first = static function (callable $rule) use ($recap, &$used): null|int {
            $found = array_keys(array_filter($recap->solves, $rule));

            foreach ([true, false] as $fresh) {
                foreach ($found as $index) {
                    if ($recap->solves[$index]->image !== null && ($fresh === false || in_array($index, $used, true) === false)) {
                        return $index;
                    }
                }
            }

            return $found[0] ?? null;
        };
        $puzzle = fn (string $key): callable => fn (int $solve): string => $this->text('moment.' . $key, ['%puzzle%' => $recap->solves[$solve]->puzzle]);

        if (isset($stats['fastest'])) {
            $add($stats['fastest']['value'], $puzzle('fastest'), self::fastest500($recap), time: true);
        }

        if (isset($stats['bests'])) {
            $add($stats['bests']['line'], $puzzle('bests'), $first(static fn (MonthRecapSolve $solve): bool => $solve->personalBest));
        }

        if (isset($stats['firsts'])) {
            $add($stats['firsts']['line'], fn (): string => $this->text('moment.firsts'), $first(static fn (MonthRecapSolve $solve): bool => $solve->firstTry));
        }

        $pieces = array_map(static fn (MonthRecapSolve $solve): int => $solve->pieces, $recap->solves);
        $most = max($pieces);

        // "The biggest one" among puzzles of one size says nothing
        if ($most > min($pieces)) {
            $add($this->pieces($most, $locale), $puzzle('biggest'), $first(static fn (MonthRecapSolve $solve): bool => $solve->pieces === $most));
        }

        if (isset($stats['busiest'])) {
            $days = self::daysOf($recap);
            $busiest = max(0, ...array_map(count(...), $days));
            $day = (int) array_find_key($days, static fn (array $solves): bool => count($solves) === $busiest);
            $date = $recap->month->setDate((int) $recap->month->format('Y'), (int) $recap->month->format('n'), $day);
            $add(
                $this->text('moment.busiest', ['%count%' => $busiest]),
                fn (): string => self::capital(self::date($date, $locale, (string) new IntlDatePatternGenerator(DateLocale::of($locale))->getBestPattern('EEEEMMMMd'))),
                $first(static fn (MonthRecapSolve $solve): bool => $solve->day === $day),
            );
        }

        return $moments;
    }

    /**
     * @return array<int, list<int>> day => its solves, only those that know their day
     */
    private static function daysOf(MonthRecap $recap): array
    {
        $days = [];

        foreach ($recap->solves as $index => $solve) {
            if ($solve->day !== null) {
                $days[$solve->day][] = $index;
            }
        }

        ksort($days);

        return $days;
    }

    /**
     * @param list<int> $days in order
     */
    private static function longestStreak(array $days): int
    {
        $longest = $run = 0;
        $before = null;

        foreach ($days as $day) {
            $run = $before !== null && $day === $before + 1 ? $run + 1 : 1;
            $longest = max($longest, $run);
            $before = $day;
        }

        return $longest;
    }

    private static function fastest500(MonthRecap $recap): null|int
    {
        $fastest = null;

        foreach ($recap->solves as $index => $solve) {
            if (
                $solve->solo && PiecesRange::classOf($solve->pieces) === 500 && $solve->seconds !== null
                && ($fastest === null || $solve->seconds < $recap->solves[$fastest]->seconds)
            ) {
                $fastest = $index;
            }
        }

        return $fastest;
    }

    /**
     * @return array{offset: int, days: int, weekdays: list<string>} a week starts on Monday, as in the activity calendar
     */
    private static function calendarOf(DateTimeImmutable $month, string $locale): array
    {
        $monday = new DateTimeImmutable('2026-01-05', new DateTimeZone('UTC'));

        return [
            'offset' => (int) $month->format('N') - 1,
            'days' => (int) $month->format('t'),
            'weekdays' => array_map(static fn (int $day): string => self::date($monday->modify("+{$day} days"), $locale, 'ccccc'), range(0, 6)),
        ];
    }

    /**
     * @return Stat
     */
    private function counted(string $key, int $number, string $locale, null|string $line = null): array
    {
        return $this->stat($key, PlainNumber::format($number, $locale), $number, $line);
    }

    /**
     * @return Stat
     */
    private function stat(string $key, string $value, int $count, null|string $line = null): array
    {
        $label = $this->text('stat.' . $key . '.label', ['%count%' => $count]);

        return [
            'name' => $this->text('stat.' . $key . '.name'),
            'value' => $value,
            'label' => $label,
            'line' => $line ?? $this->text('line', ['%value%' => $value, '%label%' => $label]),
        ];
    }

    private function pieces(int $pieces, string $locale): string
    {
        return $this->translator->trans('result_picture.draw.pieces', ['%count%' => $pieces, '%number%' => PlainNumber::format($pieces, $locale)]);
    }

    private function duration(int $seconds, string $locale): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0
            ? $this->translator->trans('statistics.page.hours_minutes', ['%hours%' => PlainNumber::format($hours, $locale), '%minutes%' => $minutes])
            : $this->translator->trans('statistics.page.minutes', ['%minutes%' => $minutes]);
    }

    private static function date(DateTimeImmutable $date, string $locale, string $pattern): string
    {
        // Through the plain day: the stored dates carry no zone
        $day = new DateTimeImmutable($date->format('Y-m-d'), new DateTimeZone('UTC'));

        return (string) new IntlDateFormatter(DateLocale::of($locale), IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, $pattern)->format($day);
    }

    private static function capital(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function text(string $key, array $parameters = []): string
    {
        return $this->translator->trans('month_recap.draw.' . $key, $parameters);
    }
}
