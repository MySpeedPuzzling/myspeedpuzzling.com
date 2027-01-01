<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The page of somebody else's stopwatch (assets/controllers/stopwatch_waiting_controller.js, assets/stopwatch_party.js): what it asks,
 * how often, and where it goes when the stopwatch started, changed or is gone
 */
final class StopwatchWaitingScriptTest extends TestCase
{
    public function testTheStartIsSeenAlsoWhenItsMessageIsLost(): void
    {
        $facts = $this->scenarios(['lost'])['lost'];

        self::assertSame([['/en/stopwatch/mine', 'replace']], $facts['visited']);
        self::assertIsArray($facts['at']);
        self::assertCount(2, $facts['at'], 'at the beginning, and once by itself');
        self::assertSame(['running', 1], [$facts['status'], $facts['laps']]);
        // The moment of the common start on this phone, whose clock is five seconds behind the server's
        self::assertSame(0, $facts['off']);
    }

    public function testTheDigitsStayInTheirCardWhenThePhoneHasLargeLetters(): void
    {
        self::assertSame(['zoom' => ['1.800', '1.800'], 'usual' => ''], $this->scenarios(['largeLetters'])['largeLetters'], 'before and after "Join"');
    }

    public function testHowOftenItAsks(): void
    {
        $facts = $this->scenarios(['rhythm', 'hidden', 'endless']);
        ['live' => $live, 'cut' => $cut, 'silent' => $silent, 'opened' => $opened, 'visited' => $visited] = $facts['rhythm'];

        self::assertIsArray($live);
        self::assertSame(0, $live[0]);

        foreach (array_slice($live, 1) as $number => $at) {
            self::assertIsNumeric($at);
            self::assertIsNumeric($live[$number]);
            // The answer itself takes 0.4 s
            self::assertGreaterThanOrEqual(17.3, $at - $live[$number], 'the connection is open');
            self::assertLessThanOrEqual(23.5, $at - $live[$number]);
        }

        self::assertSame([3, 6.4, 9.8], $cut, 'every three seconds as soon as it is not');
        self::assertIsArray($silent);
        self::assertLessThan(10, count($silent), 'a server that does not answer is asked less and less');
        self::assertSame([0], $opened, 'at once when the connection is there again');
        self::assertSame([], $visited);
        self::assertSame(['before' => 1, 'after' => 2, 'again' => 3, 'visited' => []], $facts['hidden']);
        self::assertSame(0, $facts['endless']['later'], 'not without an end');
    }

    public function testWhereItGoes(): void
    {
        $facts = $this->scenarios(['news', 'backToZero', 'gone', 'notJoined', 'running', 'screen', 'carried']);

        self::assertSame(['others' => 1, 'same' => [2, 0], 'asked' => 3, 'url' => '/ask', 'visited' => [['/en/stopwatch/one', 'replace']]], $facts['news']);
        self::assertSame([['/en/stopwatch/three', 'replace']], $facts['backToZero']['visited']);
        self::assertSame(['visited' => [['/en/stopwatch/one', 'replace']], 'asked' => 2], $facts['gone'], 'the server says that it is no longer there');
        self::assertSame(['asked' => 0, 'visited' => []], $facts['notJoined']);
        self::assertSame(['digits' => '01:02:07', 'later' => '01:07:06', 'asked' => 0], $facts['running']);
        self::assertSame(['on' => [true, 1], 'off' => [false, 0], 'again' => [true, 1], 'left' => 0, 'asked' => 0, 'visited' => []], $facts['screen'], 'the screen stays on until they say otherwise or leave');
        self::assertSame(['first' => '"mine"', 'again' => null, 'visited' => [['/en/stopwatch/mine', 'replace'], ['/en/stopwatch/mine', 'replace']]], $facts['carried']);
    }

    /**
     * "Leave this stopwatch" said "This stopwatch is no longer there." on two of four taps: a question to the server was on its way or came after
     * the tap, and its 404 opened the address of the stopwatch they were leaving
     */
    public function testWhoLeavesHearsNothingMoreOfIt(): void
    {
        $facts = $this->scenarios(['leaves'])['leaves'];

        self::assertSame(['before' => 2, 'after' => 0, 'visited' => []], $facts['onItsWay']);
        self::assertSame(['before' => 2, 'after' => 0, 'visited' => []], $facts['between']);
        self::assertSame(['atOnce' => 1, 'visited' => [['/en/stopwatch/mine', 'replace']]], $facts['failed'], 'it did not get through: they are still in');
    }

    /** An ended session answers with the sign-in page, which fetch may follow: a page with 200 is no "it has not started" */
    public function testTheSignInPageIsNoAnswer(): void
    {
        $facts = $this->scenarios(['signedOut'])['signedOut'];
        $signedOut = ['early' => 'says,leave', 'later' => 'signedOut', 'again' => 'says,leave', 'visited' => []];

        self::assertSame(['manual' => $signedOut, 'followed' => $signedOut, 'somePage' => array_replace($signedOut, ['later' => 'says,leave'])], array_map(static function (mixed $fact) use ($signedOut): array {
            self::assertIsArray($fact);

            return array_intersect_key($fact, $signedOut);
        }, $facts));
    }

    /**
     * @param list<string> $names
     * @return array<string, array<string, mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/stopwatch-waiting-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return array_combine($names, $answers);
    }
}
