<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The apps' tabs follow a language chosen in the menu sheet (assets/native_language.js in jsdom,
 * tests/native-language-harness.mjs; docs/features/mobile-apps/native-chrome.md "Choosing the language").
 */
final class NativeLanguageScriptTest extends TestCase
{
    public function testTheTabsFollowTheChoiceAndLoseNothing(): void
    {
        $visit = [['https://example.test/en/puzzle', 'replace']];
        $switched = [['page', 'en'], ['hidden'], ['elsewhere', 'cs']];
        $typed = [['page', 'en'], ['type'], ['hidden'], ['elsewhere', 'cs'], ['shown']];

        /** @var array<string, array{list<mixed>, list<mixed>}> $scenarios */
        $scenarios = [
            'iOS: the tab shown again' => [[...$switched, ['shown']], $visit],
            'Android: the shell says it' => [[['page', 'en'], ['elsewhere', 'cs'], ['shownAgain']], $visit],
            'a guest who had not chosen before' => [[['page', ''], ['elsewhere', 'cs'], ['shownAgain']], $visit],
            'a copy from before, on Back' => [[['elsewhere', 'cs'], ['page', 'en', ['copy' => true]]], $visit],
            'not while hidden' => [$switched, []],
            'nothing chosen since' => [[['page', 'cs'], ['hidden'], ['shown']], []],
            'something typed' => [$typed, []],
            'filters a Live Component filled' => [[['page', 'en'], ['filters'], ['elsewhere', 'cs'], ['shownAgain']], $visit],
            'a modal open' => [[['page', 'en'], ['modal'], ['elsewhere', 'cs'], ['shownAgain']], []],
            'a running clock' => [[['page', 'en', ['keeps' => true]], ['elsewhere', 'cs'], ['shownAgain']], []],
            // It shares the WebView with the page under it on Android: loading itself again would open it again
            'Android: the menu closing after a choice' => [[['page', 'en'], ['submit'], ['saved', true], ['shownAgain'], ['hidden'], ['shown']], []],
            'the page after the closed menu' => [[['page', 'en'], ['saved', true], ['page', 'cs'], ['elsewhere', 'de'], ['shownAgain']], $visit],
            // Loaded again for the choice: whatever language it came in, no second time
            'once' => [[...$switched, ['shown'], ['page', 'cs'], ['hidden'], ['shown']], $visit],
        ];

        $facts = $this->facts(array_map(static fn (array $scenario): array => ['steps' => $scenario[0]], array_values($scenarios)));

        foreach (array_keys($scenarios) as $index => $name) {
            self::assertSame($scenarios[$name][1], $facts[$index]['visits'], $name);
        }
    }

    public function testTheSheetSendsWhetherThePageUnderItMustStay(): void
    {
        [$plain, $typed, $clock, $refused] = $this->facts([
            ['steps' => [['page', 'en'], ['menu'], ['submit'], ['saved', true]]],
            ['steps' => [['page', 'en'], ['type'], ['menu'], ['submit'], ['saved', true]]],
            ['steps' => [['page', 'en', ['keeps' => true]], ['menu'], ['submit']]],
            ['steps' => [['page', 'en'], ['menu'], ['submit'], ['saved', false]]],
        ]);

        self::assertSame(['0', '1', '1'], [$plain['keep'], $typed['keep'], $clock['keep']]);
        self::assertSame(['cs', 'cs', 'en'], [$plain['chosen'], $typed['chosen'], $refused['chosen']]);
    }

    /**
     * @param list<array<string, mixed>> $scenarios
     * @return list<array{visits: list<mixed>, chosen: null|string, keep: string}>
     */
    private function facts(array $scenarios): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/native-language-harness.mjs']);
        $process->setInput(json_encode($scenarios, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<array{visits: list<mixed>, chosen: null|string, keep: string}> $facts */
        $facts = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        return $facts;
    }
}
