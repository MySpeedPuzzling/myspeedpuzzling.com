<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * An open list whose entries are on their way (assets/waiting_rows.js): nothing in the first second, then grey rows, words after
 * ten seconds and after a failure - never a list that is grey for ever, and never "nothing found" while nobody knows. The real
 * script and Tom Select in jsdom on a virtual clock (tests/waiting-rows-harness.mjs).
 */
final class WaitingRowsScriptTest extends TestCase
{
    private const array GREY = ['grey', 'grey', 'grey'];

    /** @var null|array<string, mixed> */
    private static null|array $facts = null;

    public function testTheFirstSearchShowsNothingThenGreyRowsThenWhatIsThere(): void
    {
        [$atOnce, $before, $after, $here] = self::steps('firstSearch');

        self::assertNull($atOnce['rows'], 'no panel in the first second');
        self::assertNull($before['rows']);
        self::assertSame(self::GREY, $after['rows'], 'and nothing to add before it is known what there is');
        self::assertSame('Loading', $after['said']);
        self::assertSame(['Raven', 'add'], $here['rows']);
    }

    public function testTheSecondCountsFromTheFirstQuestionNotFromTheLastLetter(): void
    {
        self::assertSame([null, null, self::GREY], self::facts()['typedOnDuringTheWait']);
    }

    public function testTheRowsOfTheLastAnswerStayAndFade(): void
    {
        [$atOnce, $after, $late, $here] = self::steps('nextSearch');

        self::assertSame([['Raven', 'add'], false], [$atOnce['rows'], $atOnce['faded']]);
        self::assertSame([['Raven', 'add'], true, null], [$after['rows'], $after['faded'], $after['line']]);
        self::assertSame('SlowAgain', $late['line']);
        self::assertSame([['Raven', 'Ravel', 'add'], false, null], [$here['rows'], $here['faded'], $here['line']], 'the slow answer still counts');
    }

    public function testAQuestionWithoutAnAnswerIsAskedAgain(): void
    {
        $facts = self::told('neverAnswered');
        [$late, $again, $here] = $facts['out'];

        self::assertSame([...self::GREY, 'SlowAgain'], $late['rows']);
        self::assertSame('Slow', $late['said']);
        self::assertSame(self::GREY, $again['rows'], 'the answer to the tap is there at once');
        self::assertSame(['Raven', 'add'], $here['rows']);
        self::assertSame(['ra', 'ra'], $facts['asked'] ?? null);
        self::assertSame(0, $facts['loading'] ?? null);
    }

    public function testAFailureIsSaidAndNeverLooksLikeNothingFound(): void
    {
        $facts = self::told('failed');
        [$failed, $again, $here] = $facts['out'];

        self::assertSame([['add'], 'Not loadedAgain'], [$failed['rows'], $failed['line']], 'the words stand above "Add as a new"');
        self::assertSame([['add'], 'Loading'], [$again['rows'], $again['line']], 'nothing moves under the finger');
        self::assertNull($here['line']);
        self::assertContains('Nothing found', $here['rows'] ?? []);

        [$failed, $typedOn] = self::steps('failedWithoutAdding');
        self::assertSame([[], 'Not loadedAgain'], [$failed['rows'], $failed['line']], 'the list stays open for the words');
        self::assertSame([['Nothing found'], null], [$typedOn['rows'], $typedOn['line']]);
    }

    public function testAnOlderAnswerTakesNothingAway(): void
    {
        $facts = self::facts()['olderAnswerLast'];
        self::assertIsArray($facts);
        self::assertIsArray($facts[0]);
        self::assertSame(['Ravel'], $facts[0]['rows']);
        self::assertSame(0, $facts[1], 'nobody waits for it any more');
        self::assertSame([['Ravel'], ['Ravel']], [$facts[2], $facts[3]]);

        self::assertSame([['Raven'], 0, ['Raven'], 0], self::facts()['bothAnswersCome']);
    }

    public function testUnderTheChosenBrandGreyRowsStandForTheWholeList(): void
    {
        $facts = self::told('wholeList');
        [$atOnce, $after, $typed, $late, $again] = $facts['out'];
        $grey = array_fill(0, 9, 'grey');

        self::assertSame(['Chosen'], $atOnce['rows']);
        self::assertSame([['Chosen', ...$grey], false], [$after['rows'], $after['faded']]);
        self::assertSame($grey, $typed['rows']);
        self::assertSame('SlowAgain', $late['line']);
        self::assertSame('Loading', $again['line']);
        self::assertSame(1, $facts['calls'] ?? null);

        $facts = self::told('wholeListNotLoaded');
        [$failed, $typed, $again] = $facts['out'];
        self::assertSame([[], 'Not loadedAgain'], [$failed['rows'], $failed['line']]);
        self::assertSame([['add'], 'Not loadedAgain'], [$typed['rows'], $typed['line']]);
        self::assertSame('Loading', $again['line']);
        self::assertSame(1, $facts['calls'] ?? null);
    }

    public function testThePeopleOfferedFirstComeIntoAPickerThatWorksWithoutThem(): void
    {
        [$atOnce, $grey, $typed, $late, $emptied, $again, $lost, $here] = self::steps('firstRows');

        self::assertNull($atOnce['rows']);
        self::assertSame(self::GREY, $grey['rows']);
        self::assertSame([['Raven'], false, null], [$typed['rows'], $typed['faded'], $typed['line']], 'the search needs nobody of them');
        self::assertSame([...self::GREY, 'SlowAgain'], $late['rows']);
        self::assertSame([...self::GREY, 'SlowAgain'], $emptied['rows'], 'typed and taken back');
        self::assertSame(self::GREY, $again['rows']);
        self::assertSame(self::GREY, $lost['rows'], 'the first request may still be answered');
        self::assertSame(['Anna'], $here['rows']);

        $facts = self::told('firstRowsFailed');
        self::assertSame([[], 'Not loadedAgain'], [$facts['out'][0]['rows'], $facts['out'][0]['line']]);
        self::assertSame([['Anna'], null], [$facts['out'][1]['rows'], $facts['out'][1]['line']]);
        self::assertSame([false, true], $facts['again'] ?? null);
    }

    public function testASearchThatFindsNothingDoesNotHideThatTheListIsMissing(): void
    {
        $facts = self::told('searchBesideALostList');

        self::assertSame([[], 'Not loadedAgain'], [$facts['out'][0]['rows'], $facts['out'][0]['line']]);
        self::assertSame([[], 'Not loadedAgain'], [$facts['out'][1]['rows'], $facts['out'][1]['line']]);
        self::assertSame(1, $facts['calls'] ?? null);
    }

    public function testTheOnlineEventsPagesKeepTheirWheel(): void
    {
        self::assertSame(['wheel'], self::facts()['asBefore']);
    }

    /** @return list<array{rows: null|list<string>, faded: bool, line: null|string, said: null|string}> */
    private static function steps(string $scenario): array
    {
        /** @var list<array{rows: null|list<string>, faded: bool, line: null|string, said: null|string}> $steps */
        $steps = self::facts()[$scenario];

        return $steps;
    }

    /** @return array{out: list<array{rows: null|list<string>, faded: bool, line: null|string, said: null|string}>, asked?: list<string>, loading?: int, calls?: int, again?: list<bool>} */
    private static function told(string $scenario): array
    {
        /** @var array{out: list<array{rows: null|list<string>, faded: bool, line: null|string, said: null|string}>, asked?: list<string>, loading?: int, calls?: int, again?: list<bool>} $facts */
        $facts = self::facts()[$scenario];

        return $facts;
    }

    /** @return array<string, mixed> */
    private static function facts(): array
    {
        if (self::$facts === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

            $process = new Process([$node, __DIR__ . '/waiting-rows-harness.mjs']);
            $process->mustRun();

            /** @var array<string, mixed> $facts */
            $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::$facts = $facts;
        }

        return self::$facts;
    }
}
