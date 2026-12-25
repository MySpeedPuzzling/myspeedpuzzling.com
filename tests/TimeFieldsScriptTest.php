<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\FormType\PuzzleAddFormType;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Hours, minutes and seconds of the add and edit result form select their number a moment after they get the cursor, so
 * that typing replaces it (PuzzleAddFormType::SELECT_NUMBER_ON_FOCUS). It must not happen any more once a digit is typed,
 * else the second digit replaces the first ("12" became "2"), nor once the field is left, else two fields pass the cursor
 * to each other for ever (tests/time-fields-harness.mjs, virtual clock).
 */
final class TimeFieldsScriptTest extends TestCase
{
    public function testTheNumberIsSelectedOnlyWhileNothingHappenedInTheField(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/time-fields-harness.mjs']);
        $process->setInput(json_encode(PuzzleAddFormType::SELECT_NUMBER_ON_FOCUS, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        self::assertSame([
            'calm' => ['cursor' => 'seconds', 'selected' => ['hours', 'minutes', 'seconds']],
            'fast' => ['cursor' => 'seconds', 'selected' => ['seconds']],
            'away' => ['cursor' => 'event', 'selected' => []],
            'typed' => ['empty' => '1:12:14', 'over' => '1:12:14', 'same' => '1:12:14', 'slow' => '1:12:14'],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    #[DataProvider('provideFormTypes')]
    public function testAllThreeFieldsUseIt(string $formType): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../src/FormType/' . $formType . '.php');
        preg_match_all("/'onfocus' => (.+),/", $source, $handlers);

        self::assertCount(3, $handlers[1], 'Hours, minutes and seconds');

        foreach ($handlers[1] as $handler) {
            self::assertStringEndsWith('::SELECT_NUMBER_ON_FOCUS', $handler);
        }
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
