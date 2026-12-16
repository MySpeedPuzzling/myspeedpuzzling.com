<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Nothing on the result page may hurt it (docs/features/result-page.md "Rules"): a picture that fails or comes late and a
 * frame that cannot load go away quietly, the time stays (tests/result-page-harness.mjs runs the real scripts).
 */
final class ResultPageScriptTest extends TestCase
{
    public function testAPhotoJoinsTheResultWithoutLeavingThePage(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/result-photo-harness.mjs']);
        $process->mustRun();

        /** @var array{failures: list<string>, result: array<string, array<string, mixed>>, busy: list<string>, cleared: int} $output */
        $output = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([], $output['failures']);
        self::assertSame(['adding'], $output['busy']);
        self::assertSame(11, $output['cleared'], 'six photos added here, five rounds for the editor: the pages Turbo keeps would show the result without the photo');
        self::assertSame([
            'fine' => ['stays' => true, 'sent' => ['a', 'b'], 'tokens' => 2, 'picture' => 'blob:a', 'button' => 'more', 'toast' => ['added', 'success']],
            // Room for one more, and its own photo stays on top
            'full' => ['stays' => true, 'sent' => ['a'], 'tokens' => 1, 'picture' => 'old.jpg', 'button' => 'gone', 'toast' => ['1/2 full', 'info']],
            // Sent again as the same photo
            'lost' => ['stays' => true, 'sent' => ['a', 'a'], 'tokens' => 1, 'picture' => 'blob:a', 'button' => 'more', 'toast' => ['added', 'success']],
            'refused' => ['stays' => true, 'sent' => ['a'], 'tokens' => 1, 'picture' => 'old.jpg', 'button' => 'add', 'toast' => ['failed', 'danger']],
            'broken' => ['stays' => true, 'sent' => [], 'tokens' => 0, 'picture' => 'old.jpg', 'button' => 'add', 'toast' => ['unreadable', 'danger']],
            'mixed' => ['stays' => true, 'sent' => ['b'], 'tokens' => 1, 'picture' => 'blob:b', 'button' => 'more', 'toast' => ['1/2 partial', 'danger']],
            'some' => ['sent' => ['a', 'b', 'c', 'b'], 'tokens' => 3, 'toasts' => [['2/3 partial', 'danger'], ['added', 'success']]],
            'joinedInEditor' => [
                'another' => 0, 'hidden' => 0,
                'seen' => [['fetch'], 'old.jpg'], 'failed' => 'old.jpg',
                'picking' => 'old.jpg',
                'twice' => [2, 'new.jpg'],
                'swapped' => ['new.jpg', 'more', false],
            ],
        ], $output['result']);
    }

    public function testTheTimeCountsUpFromZeroAndAlwaysEndsOnTheTrueOne(): void
    {
        $template = (string) file_get_contents(__DIR__ . '/../templates/result_page/_count_up.html.twig');
        self::assertSame(1, preg_match('~<script data-result-count-up>(.*?)</script>~s', $template, $matches));

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/result-count-up-harness.mjs']);
        $process->setInput($matches[1]);
        $process->mustRun();

        self::assertSame([
            // Before the first frame, then after 0, .4, 1.2, 2.4 and 2.5 s - as many digits as the true time has
            'minutes' => ['00:00', '00:00', '11:32', '24:20', '28:19', '28:20'],
            'hours' => ['0:00:00', '0:00:00', '0:26:32', '0:55:59', '1:05:08', '1:05:09'],
            'short' => ['0:00', '0:00', '3:20', '7:02', '8:11', '8:12'],
            'fullHour' => ['0:00:00', '0:00:00', '0:24:26', '0:51:33', '0:59:59', '1:00:00'],
            'settles' => true,
            'settlesOnce' => true,
            'again' => '28:20',
            'reduced' => '28:20',
            'background' => '28:20',
            // Said as a whole while it runs, plain text again afterwards
            'label' => ['28:20', null, null],
            'translated' => '28:20',
            'left' => ['28:20', '28:20'],
            'app' => ['00:00', '00:00', '00:00', '24:20', '28:20'],
            'appSilent' => ['00:00', '28:20'],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testFailingPicturesAndFramesGoAwayAndTheTimeStays(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/result-page-harness.mjs']);
        $process->mustRun();

        /** @var array<string, mixed> $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame([], $result['failures']);
        self::assertSame(6, $result['timesShown']);

        // The piece and its hole: over a picture that is there, once per result - a whole portrait one on a phone is 110 px wide
        self::assertSame(['good' => 2, 'again' => 0, 'broken' => 0, 'undecodable' => 0, 'late' => 0, 'narrow' => 2], $result['landing']);
        self::assertSame(['good' => 0, 'again' => 0, 'broken' => 0, 'undecodable' => 0, 'late' => 0, 'narrow' => 0], $result['afterwards'], 'nothing stays over the picture');
        self::assertTrue($result['brokenPictureHidden']);

        self::assertSame(['missing' => true, 'offline' => true, 'fine' => false], $result['hidden']);
        self::assertSame(['missing' => true, 'offline' => true], $result['prevented'], 'no "Content missing" from Turbo');
    }
}
