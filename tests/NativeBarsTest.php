<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * An app's bars go with a result: page and app share one movement, and the page says each step of it (assets/native_bars.js,
 * docs/features/mobile-apps/native-chrome.md "Together with the sheet"). What must never happen: a window that waits for an app
 * that does not answer, half of the old look and half of the new, bars that stay away.
 *
 * Runs the real window, sheet, pull and `overlay` in jsdom (tests/native-bars-harness.mjs). `cover …` in what was said is the
 * message of `overlay`, everything else one of `bars`.
 */
final class NativeBarsTest extends TestCase
{
    private const array SCENARIOS = [
        'opens', 'quickContent', 'tooLate', 'pulledAndLetGo', 'lessMotion', 'questionOverIt', 'nothingComes', 'nextPageWhileOpen',
        'anotherWhileItLeaves', 'held', 'longerPage', 'keyboard', 'neverAsked',
    ];
    private const array AWAY = ['bars-away'];
    private const array LEAVES = ['play 0 180 linear', 'done', 'cover null'];

    /** @var array<string, array<string, mixed>>|null one process for the whole class */
    private static null|array $facts = null;

    public function testTheTapAsksAndTheFirstFrameStartsTheDark(): void
    {
        self::assertSame([
            'tapped' => ['prepare card'],
            // Nothing moves yet, the content is still on its way
            'answered' => ['said' => [], 'marks' => self::AWAY, 'top' => '100px', 'open' => false],
            'opened' => ['cover card', 'play 1 200 linear', 'cover card'],
            'leaving' => ['marks' => self::AWAY],
            // `overlay` says "nothing open" last: it would bring the bars back while the sheet still goes
            'closed' => ['play 0 180 linear', 'cover card', 'done', 'cover null'],
            'marks' => [],
            'top' => '',
        ], self::facts('opens'));
        self::assertSame(['waits' => true, 'open' => true], self::facts('quickContent'), 'The content was quicker than the app');
    }

    public function testNoAnswerIn100MsAndTheWindowOpensAsBefore(): void
    {
        self::assertSame([
            'waits' => true,
            'open' => true,
            'opened' => ['said' => ['prepare card', 'done', 'cover null'], 'marks' => ['bars-stay']],
            'lateAnswer' => ['said' => ['cover null'], 'marks' => ['bars-stay']],
            'closed' => ['said' => ['cover null'], 'marks' => []],
        ], self::facts('tooLate'));
    }

    public function testTheDarkFollowsTheFinger(): void
    {
        self::assertSame([
            // 50 of 400 px
            'pulled' => ['said' => ['set 0.875'], 'dim' => '0.875'],
            'back' => ['said' => ['play 1 180 ease-out'], 'dim' => '', 'open' => true],
            'far' => ['set 0.5'],
            'dimOnItsWay' => '',
            'closed' => self::LEAVES,
            'marks' => [],
        ], self::facts('pulledAndLetGo'));
    }

    public function testLessMotionIsOneStepAndNoneIsLost(): void
    {
        self::assertSame(['said' => ['prepare card', 'play 1 0 linear', 'play 0 0 linear', 'done']], self::facts('lessMotion'));
    }

    public function testAQuestionOverItChangesNothing(): void
    {
        self::assertSame(['over' => ['said' => [], 'marks' => self::AWAY], 'closed' => self::LEAVES], self::facts('questionOverIt'));
    }

    public function testTheBarsAlwaysComeBack(): void
    {
        foreach (self::facts('nothingComes') as $way => $facts) {
            self::assertSame(['done' => 1, 'marks' => []], $facts, $way);
        }

        self::assertSame(['said' => ['done', 'cover null', 'cover null'], 'marks' => []], self::facts('nextPageWhileOpen'));
        self::assertSame([
            // Another result was tapped while the first one still went down: no `done`, the bars stay away for it
            'between' => ['play 0 180 linear'],
            'second' => ['said' => ['cover card', 'play 1 200 linear', 'cover card'], 'open' => true, 'marks' => self::AWAY],
            'closed' => self::LEAVES,
        ], self::facts('anotherWhileItLeaves'));
    }

    /** A bar at the top, a sticky one under it, one inside a box that scrolls by itself, a bar at the bottom */
    public function testWhatStandsAtTheEdgesStaysWhereItWas(): void
    {
        $asEver = ['', '40px', '0px', ''];
        $withRoom = ['0 100px', '140px', '0px', '0 -80px'];

        self::assertSame([
            'before' => $asEver,
            'withRoom' => $withRoom,
            'untilTheRoomGoes' => $withRoom,
            'after' => $asEver,
            'inTheEnd' => $asEver,
        ], self::facts('held'));
    }

    public function testAPageAtItsEndIsLongEnoughForTheRoom(): void
    {
        self::assertSame([
            // Before, tapped, open, just closed (the app was told), and after it
            'inTime' => ['', '200px', '200px', true, '200px', ''],
            'late' => ['', '200px', '200px', '200px', ''],
        ], self::facts('longerPage'));
    }

    public function testTheRoomThatGoesIsNoKeyboard(): void
    {
        self::assertSame(['inTheCard' => [true, false], 'roomGone' => false, 'onThePage' => [true, false]], self::facts('keyboard'));
    }

    public function testOnlyAResultAndNeverOnThePagesOfOnlineEvents(): void
    {
        foreach (self::facts('neverAsked') as $case => $facts) {
            self::assertSame(['asked' => false, 'open' => true], $facts, $case);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function facts(string $scenario): array
    {
        if (self::$facts === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

            $process = new Process([$node, __DIR__ . '/native-bars-harness.mjs']);
            $process->setInput(json_encode(self::SCENARIOS, JSON_THROW_ON_ERROR));
            $process->setTimeout(60);
            $process->mustRun();

            /** @var list<array<string, mixed>> $facts */
            $facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::$facts = array_combine(self::SCENARIOS, $facts);
        }

        return self::$facts[$scenario];
    }
}
