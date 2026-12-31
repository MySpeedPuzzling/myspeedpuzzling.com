<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Nationality and Time zone open their list at a person's own tap or key, as every other picker, never where a script puts the
 * cursor. What is chosen is marked and stays in view while the list gets its room above the keyboard; a look into the list
 * changes neither the saved value nor the guess (assets/long_list.js, tests/long-list-harness.mjs).
 */
final class LongListScriptTest extends TestCase
{
    /** @var null|array<string, mixed> */
    private static null|array $seen = null;

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function fields(): iterable
    {
        yield 'a saved country' => ['country, saved', 'zw', false];
        yield 'a guessed country' => ['country, a guess', 'cz', true];
        yield 'a saved time zone' => ['zone, saved', 'Mars/Two', false];
        yield 'a guessed time zone' => ['zone, a guess', 'here', true];
    }

    #[DataProvider('fields')]
    public function testTheListOpensAtTheTapWithTheChosenRowAndLookingChangesNothing(string $field, string $chosen, bool $isGuess): void
    {
        self::assertSame([
            'at first' => [$chosen, $isGuess],
            'the cursor put there by a script' => 'shut',
            'a tap after that' => $chosen,
            'the Tab key' => $chosen,
            'again, after the arrows went on and Escape' => $chosen,
            'kept in view, until a finger scrolls the list' => [$chosen],
            'after all of it' => [$chosen, $isGuess, []],
        ], self::seen()[$field]);
    }

    public function testTheLinkToTheTimeZonePutsTheCursorThereAndOpensNothing(): void
    {
        self::assertSame([true, false], self::seen()['opened through #timezone']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function seen(): array
    {
        if (self::$seen === null) {
            $node = new ExecutableFinder()->find('node');

            self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

            $process = new Process([$node, __DIR__ . '/long-list-harness.mjs'], env: ['TZ' => 'Europe/Prague']);
            $process->mustRun();

            /** @var array<string, mixed> $seen */
            $seen = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::$seen = $seen;
        }

        return self::$seen;
    }
}
