<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileInfo;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A rule says what a colour is for (`$card`, `$ink`, `$line`), not what it looks like (`$white`, `$gray-900`), or that place
 * stays light in the dark look (docs/design-system/colours-by-job.md). The rule itself is assets/build/colours-by-job.js: what
 * it would rename is red here, what it cannot decide is counted per file in LEFT.
 *
 * The site's own sheet only: the online events' pages, displays and embeds keep their colours.
 */
final class ColoursByJobGuardTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    /**
     * File => how many places a person still has to decide, at most. Fewer never fails. Written once by the renaming: until it
     * exists, main has the old names and the guard sleeps.
     */
    private const string LEFT = self::ROOT . '/tests/colours-left-for-a-person.json';

    public function testNewStylesSayWhatAColourIsFor(): void
    {
        /** @var array{unused: list<string>, changes: array<string, list<array{line: int, property: string, from: string, to: string, hint: null|string}>>, left: array<string, list<array{line: int, property: string, from: string}>>} $found */
        $found = self::node([self::ROOT . '/assets/build/colours-by-job.js', '--json', self::ROOT]);

        if (!is_file(self::LEFT)) {
            // The renaming has places it would get wrong and knows them by their selector: one that moved is said here, before it
            self::assertSame([], $found['unused'], 'EXCEPTIONS in assets/build/colours-by-job.js that find no place any more');

            return;
        }

        /** @var array<string, int> $allowed */
        $allowed = json_decode((string) file_get_contents(self::LEFT), true, flags: JSON_THROW_ON_ERROR);
        $problems = [];

        foreach ($found['changes'] as $file => $places) {
            foreach ($places as $place) {
                $problems[] = "{$file}:{$place['line']} {$place['property']}: write {$place['to']} instead of {$place['from']}"
                    . ($place['hint'] === null ? '' : " ({$place['to']} = {$place['hint']})");
            }
        }

        foreach ($found['left'] as $file => $places) {
            if (count($places) > ($allowed[$file] ?? 0)) {
                $lines = array_map(static fn (array $place): string => "{$place['line']} {$place['property']}: {$place['from']}", $places);
                $problems[] = "{$file} has " . count($places) . ' colours that do not say what they are for, ' . ($allowed[$file] ?? 0)
                    . " are allowed. Take a name from assets/styles/_colours.scss for the new one:\n    " . implode("\n    ", $lines);
            }
        }

        self::assertSame([], $problems, "\n" . implode("\n", $problems) . "\n\n"
            . 'Which name is for what: docs/design-system/colours-by-job.md. All the simple ones at once: node assets/build/colours-by-job.js --write');
    }

    public function testNoTrapsOfTheDarkLook(): void
    {
        $traps = [
            '/(?:background(?:-color)?|bg|ground)\s*:\s*(?:#\{)?\$(?:primary|success|info|warning|danger)-ink\b/' => 'an ink turns light in the dark: a ground under white words is $primary-ground, $success-ground …',
            '/rgba\(\s*\$(?:line|line-pale|fill|fill-old|button)\s*,/' => 'this colour is see-through in the dark, Sass would replace its share',
        ];
        $problems = [];
        $files = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/assets/styles', FilesystemIterator::SKIP_DOTS)), '/\.scss$/');

        foreach ($files as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);

            foreach (explode("\n", (string) file_get_contents($file->getPathname())) as $index => $line) {
                foreach ($traps as $pattern => $why) {
                    if (preg_match($pattern, $line) === 1) {
                        $problems[] = $file->getFilename() . ':' . ($index + 1) . ' ' . trim($line) . ' - ' . $why;
                    }
                }
            }
        }

        self::assertSame([], $problems, implode("\n", $problems));
    }

    #[DataProvider('places')]
    public function testThePlaceDecidesTheName(string $before, string $after): void
    {
        self::assertSame($after, self::rename($before)['source']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function places(): iterable
    {
        yield 'a ground' => ['.a { background: $white; }', '.a { background: $card; }'];
        yield 'a word' => ['.a { color: $gray-900 !important; }', '.a { color: $ink !important; }'];
        yield 'a line' => ['.a { border-top: 1px solid $gray-300; }', '.a { border-top: 1px solid $line; }'];
        yield 'the same grey, three jobs' => [
            '.a { background: $gray-300; border: 1px solid $gray-300; } .b { box-shadow: 0 0 0 1px $gray-300; }',
            '.a { background: $track; border: 1px solid $line; } .b { box-shadow: 0 0 0 1px $line; }',
        ];
        yield 'a white gap' => ['.a { box-shadow: 0 0 0 2px $white; }', '.a { box-shadow: 0 0 0 2px $behind; }'];
        yield 'a shadow' => ['.a { box-shadow: 0 1px 2px rgba($gray-900, .1); }', '.a { box-shadow: 0 1px 2px rgba($shadow-tone, .1); }'];
        yield 'a soft veil' => ['.a { background: rgba($gray-900, .07); }', '.a { background: rgba($veil, .07); }'];
        yield 'the page behind a window' => ['.a { background: rgba($gray-900, $window-dim); }', '.a { background: rgba($dim, $window-dim); }'];
        yield 'its own name' => ['.a { --window-dim: #{rgba($gray-900, $window-dim)}; }', '.a { --window-dim: #{rgba($dim, $window-dim)}; }'];
        yield 'sums' => [
            '.a { background: tint-color($primary, 90%); color: shade-color($primary, 30%); border-color: darken($line, 5%); }',
            '.a { background: ground-tint($primary, 90%); color: word-shade($primary, 30%); border-color: word-darken($line, 5%); }',
        ];
        yield 'the edge of a filled button goes with its ground' => [
            '.a { --btn-bg: #{shade-color($danger, 15%)}; --btn-border-color: #{shade-color($danger, 15%)}; } .b { --btn-border-color: #{shade-color($danger, 15%)}; }',
            '.a { --btn-bg: #{shade-color($danger, 15%)}; --btn-border-color: #{shade-color($danger, 15%)}; } .b { --btn-border-color: #{word-shade($danger, 15%)}; }',
        ];
        yield 'the pale edge of a pale card is no button' => [
            '.a { background: tint-color($success, 85%); border-color: tint-color($success, 85%); }',
            '.a { background: ground-tint($success, 85%); border-color: ground-tint($success, 85%); }',
        ];
        yield 'mixed with the ground' => ['.a { background: mix($primary, $white, 9%); }', '.a { background: mix($primary, $card, 9%); }'];
        yield 'a card that fades out' => [
            '.a { background: linear-gradient(rgba($white, 0), $white); }',
            '.a { background: linear-gradient(rgba($card, 0), $card); }',
        ];
        yield 'a custom property' => ['.a { --#{$prefix}btn-bg: #{$white}; }', '.a { --#{$prefix}btn-bg: #{$button}; }'];
        yield 'a name of the file' => ['$lg-ink: $gray-900 !default;', '$lg-ink: $ink !default;'];
        yield 'a comment' => ["// color: \$gray-900\n/* color: \$gray-900; */", "// color: \$gray-900\n/* color: \$gray-900; */"];
        yield 'white words, rings and ticks stay white' => [
            '.a { color: $white; outline: 2px solid $white; } .b { border: solid $white; border-width: 0 2px 2px 0; }',
            '.a { color: $white; outline: 2px solid $white; } .b { border: solid $white; border-width: 0 2px 2px 0; }',
        ];
        yield 'the greys themselves' => ['$gray-900: #2b3445 !default;', '$gray-900: #2b3445 !default;'];
    }

    public function testWhatItCannotDecideIsLeftForAPerson(): void
    {
        $scss = <<<'SCSS'
            .a {
                color: $white;
                background: rgba($white, .3);
            }
            SCSS;

        $result = self::rename($scss);

        self::assertSame($scss, $result['source']);
        self::assertSame([['line' => 3, 'property' => 'background', 'from' => '$white']], $result['left']);
    }

    public function testAnExceptionKnowsItsPlaceByTheSelector(): void
    {
        $exceptions = [['.menu', 'white', 'raised'], ['.row &__line', 'gray-300', 'line']];

        self::assertSame(
            '.menu { color: $ink; background: $raised; .card { background: $card; } } .big-menu { background: $card; }',
            self::rename('.menu { color: $gray-900; background: $white; .card { background: $white; } } .big-menu { background: $white; }', $exceptions)['source'],
        );
        self::assertSame(
            '.row { background: $track; &__line { background: $line; } }',
            self::rename('.row { background: $gray-300; &__line { background: $gray-300; } }', $exceptions)['source'],
        );
    }

    public function testASecondRunChangesNothing(): void
    {
        foreach (self::places() as [, $after]) {
            self::assertSame([], self::rename($after)['changes'], $after);
        }
    }

    /**
     * @param list<array{string, string, string}> $exceptions
     *
     * @return array{source: string, changes: list<array<string, mixed>>, left: list<array<string, mixed>>}
     */
    private static function rename(string $scss, array $exceptions = []): array
    {
        /** @var array{source: string, changes: list<array<string, mixed>>, left: list<array<string, mixed>>} $result */
        $result = self::node([__DIR__ . '/colours-by-job-harness.mjs'], json_encode(['scss' => $scss, 'exceptions' => $exceptions], JSON_THROW_ON_ERROR));

        return $result;
    }

    /**
     * @param list<string> $arguments
     */
    private static function node(array $arguments, null|string $input = null): mixed
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, ...$arguments], input: $input);
        $process->setTimeout(60);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
