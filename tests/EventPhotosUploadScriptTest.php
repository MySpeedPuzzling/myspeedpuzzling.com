<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/galleries.md §4.4 (E2) - the real controller of an event's Official upload
 * (assets/controllers/event_photos_upload_controller.js, real Stimulus) in jsdom (tests/event-photos-upload-harness.mjs):
 * a queue of three, each photo attached the moment it is up (its token let go by the server), never more than three
 * tokens held, Retry, a queue stopped by the event's cap, and the leave warning. What the server answers is
 * OfficialEventPhotosControllerTest; the background upload itself is assets/photo_upload.js (faked here).
 */
final class EventPhotosUploadScriptTest extends TestCase
{
    public function testAQueueOfThreeAttachesEachPhotoAndNeverHoldsMoreThanThreeTokens(): void
    {
        ['queue' => $queue] = $this->scenarios(['queue']);

        // Nothing starts before "I may publish these photos" is ticked - the box says so
        self::assertSame(['uploads' => 0, 'tiles' => 0, 'rightsError' => true], $queue['beforeRights']);

        // Seven picked, one of them no photo: six tiles, three uploads at once, three waiting
        self::assertSame(['uploads' => 3, 'field' => 'event_official', 'startUrl' => '/en/photo-upload', 'tiles' => 6, 'waiting' => 3], $queue['started']);

        // Two up: both attached at once (the page's token as X-CSRF-Token, the rights), still only three places taken
        self::assertSame(['uploads' => 3, 'attaches' => 2, 'first' => ['body' => ['photo_token' => 'tok-a', 'rights' => '1'], 'csrf' => 'page-csrf']], $queue['whileAttaching']);

        // One answered: its place goes to the next photo. Leaving now asks first - the browser and a Turbo visit alike
        self::assertSame(['uploads' => 4, 'busyLeave' => ['unloadPrevented' => true, 'visitPrevented' => true, 'asked' => 1]], $queue['afterFirst']);

        self::assertLessThanOrEqual(3, $queue['maxHeld'], 'A token is let go by its attach - never more than the running uploads');
        self::assertSame([6, 6, '6 of 6 uploaded'], [$queue['uploads'], $queue['attached'], $queue['summary']]);

        // All went up: the page is read again in place, and leaving asks nothing any more
        self::assertSame([['url' => 'https://example.test/en/events/wjpc-2024/photos?view=official', 'action' => 'replace']], $queue['visits']);
        self::assertFalse($queue['leaveAfter']);
    }

    public function testRetrySendsANotSavedAttachAgainAndUploadsAFailedPhotoAnew(): void
    {
        ['failures' => $failures] = $this->scenarios(['failures']);

        self::assertSame([
            ['state' => 'failed', 'text' => 'Not saved'],
            ['state' => 'failed', 'text' => 'Upload failed'],
            ['state' => 'failed', 'text' => 'Not a photo'],
        ], self::at($failures, 'afterFailures', 'tiles'));
        self::assertSame('0 of 3 uploaded, 3 failed', self::at($failures, 'afterFailures', 'summary'));
        self::assertTrue(self::at($failures, 'afterFailures', 'retry'));
        self::assertSame(0, self::at($failures, 'afterFailures', 'visits'));

        // Retry: the same token attached again (no second upload of it), the failed upload started anew, the unreadable
        // photo left alone
        self::assertSame(['attaches' => ['tok-a', 'tok-a'], 'uploads' => 3], $failures['retried']);

        // Not all went up: the summary stays, with "Show the new photos" instead of a reload
        self::assertSame('2 of 3 uploaded, 1 failed', self::at($failures, 'end', 'summary'));
        self::assertFalse(self::at($failures, 'end', 'retry'), 'Nothing left that a retry could help');
        self::assertTrue(self::at($failures, 'end', 'show'));
        self::assertSame([], self::at($failures, 'end', 'visits'));
    }

    public function testAPhotoTheServerRefusesIsNeverRetried(): void
    {
        ['refused' => $refused] = $this->scenarios(['refused']);

        self::assertSame([
            ['state' => 'failed', 'text' => 'Not a photo'],
            ['state' => 'failed', 'text' => 'Upload failed'],
        ], self::at($refused, 'tiles'));
        self::assertTrue(self::at($refused, 'retry'), 'Object storage down can be tried again');
    }

    public function testTheEventsCapStopsTheQueue(): void
    {
        ['stopped' => $stopped] = $this->scenarios(['stopped']);

        // The cap answered: what waited is set aside (failed, for Retry), nothing new starts
        self::assertSame(3, self::at($stopped, 'stopped', 'uploads'));
        self::assertSame(['failed', 'uploading', 'uploading', 'failed', 'failed'], array_column(self::list(self::at($stopped, 'stopped', 'tiles')), 'state'));
        self::assertSame(3, self::at($stopped, 'afterRunning', 'uploads'));
        self::assertSame(2, self::at($stopped, 'afterRunning', 'attaches'), 'A running upload is still attached - the server answers for it');
    }

    /**
     * @param list<string> $names
     * @return array<string, array<mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--no-warnings', __DIR__ . '/event-photos-upload-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        foreach ($answers as $index => $answer) {
            $crashed = $answer['crashed'] ?? null;
            self::assertNull($crashed, $names[$index] . ': ' . (is_string($crashed) ? $crashed : ''));
        }

        return array_combine($names, $answers);
    }

    /**
     * @param array<mixed> $facts
     */
    private static function at(array $facts, string|int ...$path): mixed
    {
        $value = $facts;

        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value, implode('.', $path));
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        /** @var list<array<string, mixed>> $value */
        return $value;
    }
}
