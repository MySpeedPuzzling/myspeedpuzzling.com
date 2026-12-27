<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every row of a list of times shows its date at every width (docs/features/list-of-times.md). The date stands in the
 * markup of each row (PuzzleTimesLeaderboardLimitTest, RecordsControllerTest); this reads the styles: the date once went
 * out of a full row on phones because its line had a height and hid what did not fit.
 */
final class TimesListDateGuardTest extends TestCase
{
    /** The date and the boxes it stands in */
    private const string DATE_BOXES = '/\.times-(date|under|more)(?![\w-])/';

    private const string LOSES_THE_DATE = '/^(display:\s*none|visibility:\s*(hidden|collapse)|overflow(-[xy])?:\s*(hidden|clip)|(max-)?height:(?!\s*auto)|opacity:\s*0\b|font-size:\s*0\b|@include\s+(visually-hidden|times-whole-only))/';

    public function testNoStyleTakesTheDateOutOfARow(): void
    {
        $scss = (string) file_get_contents(__DIR__ . '/../assets/styles/_times.scss');

        self::assertStringContainsString('.times-date', $scss, 'The date has another class now - the guard reads nothing.');
        self::assertSame([], self::losses($scss), 'The date of a time must stay in every row: what does not fit beside it goes to the next line (docs/features/list-of-times.md).');
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function styles(): iterable
    {
        yield 'a line of one height that hides the rest' => ['.times-more { height: 20px; }', 1];
        yield 'left out when the line is full' => ['.times-date { @include times-whole-only(0px); }', 1];
        yield 'nested, on a small phone' => ['@container times (max-width: 345px) { .times-row { .times-pills, .times-date { display: none; } } }', 1];
        yield 'the row\'s line' => ['.times-row { .times-under { overflow: hidden } }', 1];
        yield 'the names of the columns' => ['.times-head { .times-date { @include visually-hidden; } }', 0];
        yield 'another part of the row' => ['.times-row { .times-under { color: red; } .times-facts { display: none; } }', 0];
        yield 'the empty box before the gaps' => ['.times-under { &::before { visibility: hidden; height: 20px; } }', 0];
        yield 'a comment' => ['.times-date { // display: none' . "\n" . ' height: auto; min-height: 20px; }', 0];
    }

    #[DataProvider('styles')]
    public function testItSeesAStyleThatHidesTheDate(string $scss, int $losses): void
    {
        self::assertCount($losses, self::losses($scss));
    }

    /**
     * @return list<string>
     */
    private static function losses(string $scss): array
    {
        $scss = (string) preg_replace(['#/\*.*?\*/#s', '#(?<!:)//[^\n]*#', '/#\{[^{}]*\}/'], ['', '', 'x'], $scss);
        $open = [];
        $losses = [];

        foreach (preg_split('/(?<=[{};])/', $scss) ?: [] as $part) {
            $part = trim((string) preg_replace('/\s+/', ' ', $part));

            if (str_ends_with($part, '{')) {
                $open[] = trim(substr($part, 0, -1));

                continue;
            }

            $selector = array_last(array_filter($open, static fn (string $line): bool => !str_starts_with($line, '@'))) ?? '';
            $declaration = trim($part, '; }');

            if (
                preg_match(self::DATE_BOXES, $selector) === 1
                && !str_contains($selector, '::')
                && !str_contains(implode(' ', $open), '.times-head')
                && preg_match(self::LOSES_THE_DATE, $declaration) === 1
            ) {
                $losses[] = implode(' > ', $open) . ': ' . $declaration;
            }

            if (str_ends_with($part, '}')) {
                array_pop($open);
            }
        }

        return $losses;
    }
}
