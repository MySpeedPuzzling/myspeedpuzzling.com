<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The apps' Me tab opens its menu again, except over work that is not saved (assets/native_unsaved_work.js in jsdom,
 * tests/native-unsaved-work-harness.mjs; docs/features/mobile-apps/native-chrome.md "Me always opens the menu").
 */
final class NativeUnsavedWorkScriptTest extends TestCase
{
    private const string FORM = '<form method="post" id="form"><input id="field" value="old"><input type="file" id="file"><select id="select"><option>a</option><option>b</option></select></form>';
    private const string MODAL = '<div class="modal show" id="modal"><turbo-frame id="frame">' . self::FORM . '</turbo-frame></div>';
    private const string DIALOG = '<dialog class="modal" open><turbo-frame id="frame">' . self::FORM . '</turbo-frame></dialog>';

    public function testOnlyWorkThatIsNotSavedKeepsThePage(): void
    {
        $refused = str_replace('old', 'typed', self::FORM);

        /** @var array<string, array{bool, array{body: string, steps?: list<array<mixed>>, formPage?: bool}}> $scenarios */
        $scenarios = [
            'a page without a form' => [false, ['body' => '<p>Statistics</p>']],
            'a form nobody touched' => [false, ['body' => self::FORM, 'formPage' => true]],
            'something typed' => [true, ['body' => self::FORM, 'steps' => [['type', 'field']]]],
            'typed and taken back' => [false, ['body' => self::FORM, 'steps' => [['type', 'field'], ['type', 'field', 'old']]]],
            'something chosen' => [true, ['body' => self::FORM, 'steps' => [['choose', 'select', 1]]]],
            'a picture chosen' => [true, ['body' => self::FORM, 'steps' => [['file', 'file']]]],
            'typed with the keyboard only' => [true, ['body' => self::FORM, 'steps' => [['tabInto', 'field']]]],
            'a guess of a script, then only scrolled' => [false, ['body' => self::FORM, 'steps' => [['script', 'field'], ['tap', 'form']]]],
            'a guess of a script, then typed over' => [true, ['body' => self::FORM, 'steps' => [['script', 'field'], ['type', 'field']]]],
            'a guess of a script after the first touch' => [false, ['body' => self::FORM, 'steps' => [['tap', 'form'], ['script', 'field'], ['autosaved', 'form']]]],
            'filled by a script' => [false, ['body' => self::FORM, 'steps' => [['script', 'field']]]],
            'picked in a list a script shows' => [true, ['body' => self::FORM . '<div class="ts-dropdown" id="list"></div>', 'steps' => [['tap', 'list'], ['script', 'field']]]],
            'a filter' => [false, ['body' => '<form method="get"><input id="field"></form>', 'formPage' => true, 'steps' => [['type', 'field']]]],
            'a search' => [false, ['body' => '<input type="search" id="field">', 'formPage' => true, 'steps' => [['type', 'field']]]],
            'a Live Component\'s filter' => [false, ['body' => '<div data-controller="live"><input id="field"></div>', 'steps' => [['type', 'field']]]],
            'a form a script sends' => [true, ['body' => '<form><textarea id="field"></textarea></form>', 'formPage' => true, 'steps' => [['type', 'field']]]],
            'saved in place' => [false, ['body' => self::FORM, 'steps' => [['type', 'field'], ['submitted', 'form', true]]]],
            'a switch that saves itself' => [false, ['body' => self::FORM, 'steps' => [['choose', 'select', 1], ['autosaved', 'form']]]],
            'another form of the page saved' => [true, ['body' => self::FORM . '<form method="post" id="other"></form>', 'steps' => [['type', 'field'], ['submitted', 'other', true]]]],
            'saved, then typed again' => [true, ['body' => self::FORM, 'steps' => [['type', 'field'], ['submitted', 'form', true], ['type', 'field', 'more']]]],
            'refused: the typed text is the server\'s now' => [true, ['body' => self::FORM, 'steps' => [['type', 'field'], ['submitted', 'form', false, $refused]]]],
            'refused, then another form of the page saved' => [true, ['body' => self::FORM . '<form method="post" id="other"></form>', 'steps' => [['type', 'field'], ['submitted', 'form', false, $refused . '<form method="post" id="other"></form>'], ['submitted', 'other', true]]]],
            'refused, then saved' => [false, ['body' => self::FORM, 'steps' => [['type', 'field'], ['submitted', 'form', false, $refused], ['submitted', 'form', true]]]],
            'refused, then another page' => [false, ['body' => self::FORM, 'steps' => [['type', 'field'], ['submitted', 'form', false, $refused], ['load', '<p>Statistics</p>' . self::FORM]]]],
            'typed in an open window' => [true, ['body' => self::MODAL, 'steps' => [['type', 'field']]]],
            'typed in a window closed since' => [false, ['body' => self::MODAL, 'steps' => [['type', 'field'], ['close', 'modal']]]],
            'typed in an open <dialog>' => [true, ['body' => self::DIALOG, 'steps' => [['type', 'field']]]],
            'typed in a closed <dialog>' => [false, ['body' => str_replace(' open>', '>', self::DIALOG), 'steps' => [['type', 'field']]]],
            'refused in a window closed since' => [false, ['body' => self::MODAL, 'steps' => [['type', 'field'], ['submitted', 'form', false], ['close', 'modal']]]],
            'the page itself would ask before leaving' => [true, ['body' => '<p>Compete</p>', 'steps' => [['guard']]]],
        ];

        $answers = $this->answers(array_map(static fn (array $scenario): array => $scenario[1], array_values($scenarios)));

        foreach (array_keys($scenarios) as $index => $name) {
            self::assertSame($scenarios[$name][0], $answers[$index]['unsaved'], $name);
            // Asked only: the data import's page does not take it as being left (data_import_reload_guard.js)
            self::assertFalse($answers[$index]['importLeaving'], $name);
        }
    }

    /**
     * @param list<array<string, mixed>> $scenarios
     * @return list<array{unsaved: bool, importLeaving: bool}>
     */
    private function answers(array $scenarios): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-unsaved-work-harness.mjs']);
        $process->setInput(json_encode($scenarios, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<array{unsaved: bool, importLeaving: bool}> $answers */
        $answers = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        return $answers;
    }
}
