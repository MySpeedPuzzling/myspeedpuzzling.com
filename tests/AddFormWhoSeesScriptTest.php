<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Who can see this puzzle?" of the add form while it is filled in (docs/features/data-import/unlisted-puzzles.md "On the add
 * form"): the real controller in jsdom (tests/add-form-who-sees-harness.mjs). What is saved is AddFormWhoSeesTest's.
 */
final class AddFormWhoSeesScriptTest extends TestCase
{
    private const array EVERYBODY = ['answer' => 'everybody', 'question' => true, 'notice' => false, 'off' => false, 'typed' => 'Zq Garten', 'switchedOn' => true, 'needed' => 'true', 'focus' => null];

    public function testTheAnswerChangesTheFormInPlaceAndEveryWayBackIsOpen(): void
    {
        $facts = $this->facts();
        $onlyMe = [...self::EVERYBODY, 'answer' => 'me', 'off' => true, 'needed' => 'false'];

        self::assertSame(self::EVERYBODY, $facts['start']);
        self::assertSame($onlyMe, $facts['onlyMe'], 'What was typed or switched on in a field without a place stays in it');
        self::assertSame(self::EVERYBODY, $facts['everybody'], 'Back with "Everybody", unchanged');

        // The form of a stopwatch does not ask in Speed and Relax - "Only me" taken along says why it cannot be
        self::assertSame([...self::EVERYBODY, 'question' => false], $facts['everybodyInSpeed']);
        self::assertSame([...$onlyMe, 'question' => false, 'notice' => true], $facts['onlyMeInSpeed']);
        self::assertSame([...$onlyMe, 'focus' => 'collection'], $facts['backToCollection']);
        self::assertSame([...self::EVERYBODY, 'question' => false, 'focus' => 'speed_puzzling'], $facts['shownToEverybody'], 'The button is gone, the focus is not');

        // The browser brought the answer back, and a form set aside connects again on the same elements
        self::assertSame($onlyMe, $facts['restored']);
        self::assertSame(self::EVERYBODY, $facts['connectedAgain']);
        self::assertSame(self::EVERYBODY['answer'], $facts['leftAlone'], 'A form that is gone hears nothing');

        // Every other form asks there too, and nothing is pale while an existing puzzle is chosen
        self::assertSame($onlyMe, $facts['onlyMeWithASolve']);
        self::assertSame(self::EVERYBODY, $facts['existingPuzzle']);
        self::assertSame($onlyMe, $facts['newPuzzleAgain']);

        // Refused with the time of a stopwatch: the notice is shown and has the focus, and a form that connects again stays where it is
        self::assertSame(['notice' => true, 'focus' => true], $facts['refused']);
        self::assertSame([[true, 'center']], $facts['shownAt']);
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/add-form-who-sees-harness.mjs']);
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array<string, mixed> $facts */
        $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $facts;
    }
}
