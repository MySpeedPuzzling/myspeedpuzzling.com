<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Hours, minutes and seconds of the add and edit result form select their number a moment after they get the cursor, so
 * that typing replaces it. Selecting moves the cursor: a field that lost it in the meantime must not take it back, else two
 * fields entered quickly pass it to each other for ever (tests/time-fields-harness.mjs, virtual clock).
 */
final class TimeFieldsScriptTest extends TestCase
{
    #[DataProvider('provideFormTypes')]
    public function testAFieldLeftInTheMeantimeDoesNotTakeTheCursorBack(string $formType): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../src/FormType/' . $formType . '.php');
        preg_match_all("/'onfocus' => '([^']+)'/", $source, $handlers);
        self::assertCount(3, $handlers[1], 'Hours, minutes and seconds');

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/time-fields-harness.mjs']);
        $process->setInput(json_encode($handlers[1], JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        self::assertSame([
            'calm' => ['cursor' => 'seconds', 'selected' => ['hours', 'minutes', 'seconds']],
            'fast' => ['cursor' => 'seconds', 'selected' => ['seconds']],
            'away' => ['cursor' => 'event', 'selected' => []],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFormTypes(): iterable
    {
        yield 'add' => ['PuzzleAddFormType'];
        yield 'edit' => ['EditPuzzleSolvingTimeFormType'];
    }
}
