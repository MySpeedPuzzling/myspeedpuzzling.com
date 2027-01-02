<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The puzzle's name in a table of results (docs/features/result-row.md) has room beside every set of columns. The columns once
 * followed the window: the table beside a profile's side column got the widths of a full page, and the name 19 to 79 px -
 * "Won|der". No browser here: this adds up the columns the styles give the table at the widths it really has.
 */
final class ResultTableWidthTest extends TestCase
{
    private const string STYLES = __DIR__ . '/../assets/styles/';

    /** With words of up to 20 letters whole, at 16 px */
    private const int ROOM_FOR_THE_NAME = 200;

    /** Before the puzzle */
    private const int CELL_PADDING = 20;

    /** The table over the full page: a window of 992 (with and without a scrollbar), 1024, 1100, 1199, 1200 and from 1280 px, and where a form begins */
    private const array FULL_PAGE = [941, 958, 990, 1066, 1140, 1147, 1163, 1164, 1190, 1219, 1220, 1224];

    /** Beside the side column of a profile: a window of 1200 (with and without a scrollbar) and from 1280 px */
    private const array BESIDE_A_COLUMN = [721, 738, 798];

    /**
     * @return iterable<string, array{list<string>, list<int>}>
     */
    public static function tables(): iterable
    {
        foreach ([[], ['menu'], ['social'], ['social', 'menu']] as $more) {
            $name = $more === [] ? '' : ' with ' . implode(' and ', $more);

            yield 'Results, solo' . $name => [['place', 'ppm', ...$more], self::FULL_PAGE];
            yield 'Results, pairs and teams' . $name => [['ppm', ...$more], self::FULL_PAGE];
            yield 'Recent activity' . $name => [['who', 'when', ...$more], self::FULL_PAGE];
            yield 'a profile on a small window' . $name => [['when', ...$more], self::FULL_PAGE];
            yield 'my profile' . $name => [['when', 'beside', ...$more], self::BESIDE_A_COLUMN];
            yield 'somebody\'s profile' . $name => [['when', 'beside', 'others', ...$more], self::BESIDE_A_COLUMN];
        }

        yield 'the results of a pair or team' => [[], self::FULL_PAGE];
    }

    /**
     * @param list<string> $columns
     * @param list<int> $tableWidths
     */
    #[DataProvider('tables')]
    public function testThePuzzlesNameHasRoom(array $columns, array $tableWidths): void
    {
        foreach ($tableWidths as $tableWidth) {
            self::assertGreaterThanOrEqual(self::ROOM_FOR_THE_NAME, self::roomForTheName($columns, $tableWidth), sprintf('A table of %d px', $tableWidth));
        }
    }

    /**
     * With large letters the table gives way to the phone's rows: `.result-rows` has a letter size of its own, the query asks for em of
     * it. At usual letters no table may be that narrow, and at 150 % in a browser each one has to be.
     */
    public function testTheTableGivesWayOnlyToLargeLetters(): void
    {
        self::assertSame(1, preg_match('/^\$result-table-letters: ([\d.]+)em;$/m', self::read('_result-row.scss'), $limit));
        self::assertSame(1, preg_match('/\.result-rows \{\s+--result-letters: ([\d.]+)rem;/', self::read('_profile-page.scss'), $beside));

        foreach ([[self::FULL_PAGE, 1.0], [self::BESIDE_A_COLUMN, (float) $beside[1]]] as [$tables, $size]) {
            foreach ($tables as $table) {
                // The root grows to 18 px at a window of 1200 px. The larger one is the harder one here
                self::assertGreaterThan((float) $limit[1], $table / (($table < 941 || $table > 1140 ? 18 : 17) * $size), sprintf('A table of %d px gives way at usual letters', $table));
            }

            // At 150 % the sides of the page take 18 px more of it, a side column 36
            self::assertLessThan((float) $limit[1], (max($tables) - ($size < 1 ? 36 : 18)) / (27 * $size), 'The widest table stays at 150 %');
        }

        // Beside a side column already at 125 %: the names of people were cut there and the longest words of a puzzle's name broke
        self::assertLessThan((float) $limit[1], (max(self::BESIDE_A_COLUMN) - 18) / (22.5 * (float) $beside[1]), 'The table beside a side column stays at 125 %');
    }

    public function testOnlyTheTableItselfSaysHowWideItsColumnsAre(): void
    {
        $offenders = [];

        foreach (new Finder()->files()->in(self::STYLES)->name('*.scss') as $file) {
            foreach (self::declarations($file->getContents()) as [$path, $name]) {
                $column = preg_match('/\.result-(col|row)-(picture|who|puzzle|labels|social|place|ppm|day|when|time|menu)\b/', $path) === 1;
                $width = $column && in_array($name, ['width', 'min-width', 'max-width'], true);

                if ($width && $file->getFilename() !== '_result-row.scss') {
                    $offenders[] = $file->getFilename() . ': ' . $path;
                }

                // The switch to the phone's rows is the window's, nothing else
                if ($column && ($width || $name === 'display') && preg_match('/@media (?!\((min-width: \$result-row-wide|max-width: \$result-row-phone)\))/', $path) === 1) {
                    $offenders[] = $file->getFilename() . ' asks the window: ' . $path;
                }
            }
        }

        self::assertSame([], $offenders, 'A column of the results has its width in _result-row.scss, by the width of the table (docs/features/result-row.md).');
    }

    /**
     * @param list<string> $columns
     */
    private static function roomForTheName(array $columns, int $tableWidth): float
    {
        $scss = self::read('_result-row.scss');
        $has = static fn (string $column): bool => in_array($column, $columns, true);
        $more = $has('place') || $has('who');

        $narrowBelow = self::variable($scss, match (true) {
            $has('who') && $has('menu') => 'result-table-narrow-most',
            $more => 'result-table-narrow-more',
            default => 'result-table-narrow',
        });
        $form = match (true) {
            $tableWidth < $narrowBelow => 'narrow',
            $tableWidth >= self::variable($scss, $more ? 'result-table-wide-more' : 'result-table-wide') => 'wide',
            default => 'table',
        };

        $ppmFrom = self::variable($scss, 'result-table-ppm');
        $widths = [];

        foreach ([...self::declarations($scss), ...self::declarations(self::read('_profile-page.scss'))] as [$path, $name, $value]) {
            if (!self::isFor($path, $columns, $form) || ($tableWidth < $ppmFrom && str_contains($path, '(min-width: $result-table-ppm)'))) {
                continue;
            }

            if ($form === 'narrow' && preg_match('/^--result-(picture|who|social|place|when|time|menu-column)$/', $name, $matches) === 1) {
                $widths[$matches[1]] = $value;
            } elseif ($form !== 'narrow' && $name === 'width') {
                foreach (['picture', 'who', 'labels', 'social', 'place', 'ppm', 'day', 'when', 'time', 'menu'] as $column) {
                    if (preg_match('/(?:^|\s)\.result-col-' . $column . '(?![\w-])/', substr($path, (int) strrpos($path, '{'))) === 1) {
                        $widths[$column] = $value;
                    }
                }
            }
        }

        if ($form !== 'narrow') {
            $shown = ['picture', 'labels', 'time', $has('when') ? 'when' : 'day', ...array_intersect($columns, ['who', 'social', 'place', 'menu'])];

            if ($has('ppm') && $tableWidth >= $ppmFrom) {
                $shown[] = 'ppm';
            }

            $widths = array_intersect_key($widths, array_flip($shown));
            self::assertCount(count($shown), $widths, 'A column without a width: the test does not find it any more.');
        } else {
            self::assertCount(7, $widths, 'A column without a width: the test does not find it any more.');
        }

        // Columns without a width share the rest with the puzzle
        $rest = $tableWidth - array_sum(array_map(self::atUsualLetters(...), $widths));

        return $rest / (1 + count(array_keys($widths, 'auto', true))) - self::CELL_PADDING;
    }

    /**
     * `calc(88px * min(var(--letters, 1), 1.4) + 10px)` is 98, `result-day(114px)` is 114
     */
    private static function atUsualLetters(string $width): float
    {
        preg_match_all('/([\d.]+)px/', $width, $px);

        return array_sum(array_map(floatval(...), $px[1]));
    }

    /**
     * @param list<string> $columns
     */
    private static function isFor(string $path, array $columns, string $form): bool
    {
        // A shorter word in some languages: the longest counts
        if (!str_contains($path, '.result-table') || str_contains($path, ':lang(') || str_contains($path, '$result-row-phone')) {
            return false;
        }

        foreach (['narrow', 'wide'] as $other) {
            if (str_contains($path, '@include result-table-' . $other) && $form !== $other) {
                return false;
            }
        }

        $asks = [
            'social' => ':has(.social-compact)',
            'place' => '.result-table-place',
            'menu' => '.result-table-menu',
            'when' => ':has(.result-col-when)',
            'who' => '.result-table-people',
            'beside' => '.profile-body--columns',
            'others' => '.profile-body--others',
        ];

        foreach ($asks as $column => $selector) {
            $there = in_array($column, $columns, true);
            $without = str_replace(':not(' . $selector . ')', '', $path);

            if (($without !== $path && $there) || (str_contains($without, $selector) && !$there)) {
                return false;
            }
        }

        return true;
    }

    /**
     * In the order of the sheet, each with all the blocks around it
     *
     * @return list<array{string, string, string}>
     */
    private static function declarations(string $scss): array
    {
        $scss = (string) preg_replace(['#/\*.*?\*/#s', '#(?<!:)//[^\n]*#', '/#\{([^{}]*)\}/'], ['', '', '$1'], $scss);
        $open = [];
        $declarations = [];

        foreach (preg_split('/(?<=[{};])/', $scss) ?: [] as $part) {
            $part = trim((string) preg_replace('/\s+/', ' ', $part));

            if (str_ends_with($part, '{')) {
                $open[] = trim(substr($part, 0, -1));
            } elseif (str_ends_with($part, '}')) {
                array_pop($open);
            } elseif (preg_match('/^([\w-]+): (.+);$/', $part, $matches) === 1) {
                $declarations[] = [implode(' { ', $open), $matches[1], $matches[2]];
            }
        }

        return $declarations;
    }

    private static function variable(string $scss, string $name): int
    {
        self::assertSame(1, preg_match('/^\$' . $name . ': (\d+)px;$/m', $scss, $matches), $name);

        return (int) $matches[1];
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents(self::STYLES . $file);
    }
}
