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
        self::assertSame(6, $output['cleared'], 'the pages Turbo keeps would show the result without the photo');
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
        ], $output['result']);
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
        self::assertSame(5, $result['timesShown']);

        // The piece and its hole: over a picture that is there, once per result - a whole portrait one on a phone is 110 px wide
        self::assertSame(['good' => 2, 'again' => 0, 'broken' => 0, 'undecodable' => 0, 'late' => 0, 'narrow' => 2], $result['landing']);
        self::assertSame(['good' => 0, 'again' => 0, 'broken' => 0, 'undecodable' => 0, 'late' => 0, 'narrow' => 0], $result['afterwards'], 'nothing stays over the picture');
        self::assertTrue($result['brokenPictureHidden']);

        self::assertSame(['missing' => true, 'offline' => true, 'fine' => false], $result['hidden']);
        self::assertSame(['missing' => true, 'offline' => true], $result['prevented'], 'no "Content missing" from Turbo');
    }
}
