<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The dark look is a sheet over app.css that holds only what turns (docs/design-system/dark.md, assets/build/only-what-turns.js).
 * The whole real sheet is checked by .github/workflows/styles.yml (assets/build/check-dark.js).
 */
final class DarkSheetStepTest extends TestCase
{
    #[DataProvider('sheets')]
    public function testItKeepsEveryLineOfWhatTurns(string $light, string $dark, string $expected): void
    {
        self::assertSame(['css' => $expected], self::step($light, $dark));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function sheets(): iterable
    {
        yield 'a colour that stays comes too, or the one that turned would win over it' => [
            '.btn{color:black;margin:0}.btn-primary{color:white}',
            '.btn{color:silver;margin:0}.btn-primary{color:white}',
            '.btn{color:silver}.btn-primary{color:white}',
        ];
        yield 'a shorthand and its parts belong together' => [
            '.a{border:1px solid red;border-radius:2px}.b{border-top-color:blue}.c{border-width:0}',
            '.a{border:1px solid tan;border-radius:2px}.b{border-top-color:blue}.c{border-width:0}',
            '.a{border:1px solid tan}.b{border-top-color:blue}.c{border-width:0}',
        ];
        yield 'a custom property' => [
            ':root{--line:red;--gap:1px}.x{--line:blue;color:red}',
            ':root{--line:tan;--gap:1px}.x{--line:blue;color:red}',
            ':root{--line:tan}.x{--line:blue}',
        ];
        yield 'where a rule stands' => [
            '@media (min-width:1px){.a{color:red}.b{color:red}}.c{color:red}',
            '@media (min-width:1px){.a{color:tan}.b{color:red}}.c{color:red}',
            '@media (min-width:1px){.a{color:tan}.b{color:red}}.c{color:red}',
        ];
        yield 'an animation is whole or not there' => [
            '@keyframes a{from{color:red;top:0}}@keyframes b{from{color:red}}',
            '@keyframes a{from{color:tan;top:0}}@keyframes b{from{color:red}}',
            '@keyframes a{from{color:tan;top:0}}',
        ];
        yield 'what only the dark look has' => ['.a{color:red}', '.a{color:red}:root{color-scheme:dark}', ':root{color-scheme:dark}'];
    }

    public function testItStopsWhereItCannotKeepItsPromise(): void
    {
        self::assertStringContainsString('may change values only', self::step('.a{color:red}.b{top:0}', '.a{color:tan}')['error'] ?? '');
        self::assertStringContainsString('Is it part of a shorthand?', self::step('.a{margin:0}', '.a{margin:1px}')['error'] ?? '');
        self::assertStringContainsString('"all" sets every property back', self::step('.a{color:red}.b{all:unset}', '.a{color:tan}.b{all:unset}')['error'] ?? '');
        // The page's self-heal takes an empty sheet for a broken one and loads the page again and again
        self::assertStringContainsString('empty', self::step('.a{color:red}', '.a{color:red}')['error'] ?? '');
    }

    /**
     * @return array{css?: string, error?: string}
     */
    private static function step(string $light, string $dark): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/only-what-turns-harness.mjs'], input: json_encode(['light' => $light, 'dark' => $dark], JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array{css?: string, error?: string} $answer */
        $answer = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }
}
