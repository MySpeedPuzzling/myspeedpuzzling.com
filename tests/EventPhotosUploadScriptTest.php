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
    private const string UUID_V7 = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    public function testAQueueOfThreeAttachesEachPhotoAndNeverHoldsMoreThanThreeTokens(): void
    {
        ['queue' => $queue] = $this->scenarios(['queue']);

        // Nothing starts before "I may publish these photos" is ticked - the box says so
        self::assertSame(['uploads' => 0, 'tiles' => 0, 'rightsError' => true], $queue['beforeRights']);

        // Seven picked, one of them no photo: six tiles, three uploads at once, three waiting
        self::assertSame(['uploads' => 3, 'field' => 'event_official', 'startUrl' => '/en/photo-upload', 'tiles' => 6, 'waiting' => 3], $queue['started']);

        // Two up: both attached at once (the photo's own id, the page's token as X-CSRF-Token, the rights), still only
        // three places taken
        $photoId = self::at($queue, 'whileAttaching', 'first', 'body', 'photo_id');
        self::assertIsString($photoId);
        self::assertMatchesRegularExpression(self::UUID_V7, $photoId);
        self::assertSame(['uploads' => 3, 'attaches' => 2, 'first' => ['body' => ['photo_id' => $photoId, 'photo_token' => 'tok-a', 'rights' => '1'], 'csrf' => 'page-csrf']], $queue['whileAttaching']);

        // One answered: its place goes to the next photo. Leaving now asks first - the browser and a Turbo visit alike
        self::assertSame(['uploads' => 4, 'busyLeave' => ['unloadPrevented' => true, 'visitPrevented' => true, 'asked' => 1, 'visits' => 0]], $queue['afterFirst']);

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
            // Its first byte can be read, the whole photo cannot
            ['state' => 'failed', 'text' => 'Not a photo'],
        ], self::at($failures, 'afterFailures', 'tiles'));
        self::assertSame(['empty', 'unreadable'], $failures['reasons']);
        // What goes up is a copy in memory, not the device's file
        self::assertSame(['another' => true, 'name' => 'a.jpg', 'type' => 'image/jpeg', 'date' => true, 'size' => 10], $failures['copy']);
        self::assertSame('0 of 4 uploaded, 4 failed', self::at($failures, 'afterFailures', 'summary'));
        self::assertTrue(self::at($failures, 'afterFailures', 'retry'));
        self::assertSame(0, self::at($failures, 'afterFailures', 'visits'));

        // Retry: the same token attached again (no second upload of it), the failed upload started anew, the unreadable
        // photo left alone
        self::assertSame(['attaches' => ['tok-a', 'tok-a'], 'uploads' => 3], $failures['retried']);

        // Not all went up: the summary stays, with "Show the new photos" instead of a reload
        self::assertSame('2 of 4 uploaded, 2 failed', self::at($failures, 'end', 'summary'));
        self::assertFalse(self::at($failures, 'end', 'retry'), 'Nothing left that a retry could help');
        self::assertTrue(self::at($failures, 'end', 'show'));
        self::assertSame([], self::at($failures, 'end', 'visits'));
    }

    /**
     * The attach was stored but its answer got lost (the connection dropped): Retry sends the same token with the same
     * photo id - the server answers "added" for a photo it has (AddEventPhotoHandler), so it is never uploaded or added
     * twice
     */
    public function testAnAttachWhoseAnswerGotLostIsSentAgainAsTheSamePhoto(): void
    {
        ['lostAnswer' => $lost] = $this->scenarios(['lostAnswer']);

        self::assertSame([['state' => 'failed', 'text' => 'Not uploaded']], self::at($lost, 'afterLost', 'tiles'));
        self::assertTrue(self::at($lost, 'afterLost', 'retry'));

        $bodies = self::list(self::at($lost, 'bodies'));
        self::assertCount(2, $bodies);
        self::assertSame($bodies[0], $bodies[1], 'The same photo id and token again');
        self::assertIsString($bodies[0]['photo_id'] ?? null);
        self::assertMatchesRegularExpression(self::UUID_V7, $bodies[0]['photo_id']);
        self::assertSame(1, self::at($lost, 'uploads'), 'Never uploaded again');
        self::assertSame([['state' => 'added', 'text' => 'Added']], self::at($lost, 'tiles'));
        self::assertSame('1 of 1 uploaded', self::at($lost, 'summary'));
        self::assertSame(1, self::at($lost, 'visits'));
    }

    /**
     * An upload that expired before its attach is uploaded anew on Retry - and attached with the photo's same id;
     * another photo has its own
     */
    public function testAPhotoUploadedAnewKeepsItsId(): void
    {
        ['goneReupload' => $gone] = $this->scenarios(['goneReupload']);

        self::assertSame(3, self::at($gone, 'uploads'));
        $bodies = self::list(self::at($gone, 'bodies'));
        self::assertSame(['tok-a', 'tok-b', 'tok-a2'], array_column($bodies, 'photo_token'));
        self::assertSame($bodies[0]['photo_id'], $bodies[2]['photo_id']);
        self::assertNotSame($bodies[0]['photo_id'], $bodies[1]['photo_id']);
    }

    public function testALinkWhilePhotosGoUpAsksWithTheSitesOwnQuestion(): void
    {
        ['leaving' => $leaving, 'leavingInTheApp' => $app] = $this->scenarios(['leaving', 'leavingInTheApp']);

        // As "Leave without sending?" (_leave_question.html.twig): "Stay here" is the main button, the last one, "Leave" has red words
        self::assertSame(['Leave the page?', 'Still uploading.', 'Leave', 'Stay here'], $leaving['words']);
        self::assertSame(['btn btn-delete', 'btn btn-primary question-yes'], $leaving['looks']);
        self::assertSame(['prevented' => true, 'open' => false, 'visits' => 0, 'uploading' => 'uploading', 'browserAsks' => true, 'afterEscape' => ['open' => false, 'visits' => 0]], $leaving['stayed']);
        self::assertSame(
            ['visits' => [['url' => 'https://example.test/en/next', 'action' => null]], 'stopped' => 0, 'browserAsks' => false],
            $leaving['left'],
            'After "Leave" neither the visit nor the browser asks again',
        );
        self::assertSame(0, $leaving['confirms'], "The browser's grey box never opens");

        self::assertSame(['visits' => 1, 'stopped' => 0, 'confirms' => ['Leave the page? Still uploading.']], $app['left']);
        self::assertSame(['visits' => 1, 'confirms' => 2], $app['again'], 'The page under the next screen still asks');
    }

    public function testTheQuestionGoesWithTheLastPhoto(): void
    {
        ['upWhileAsked' => $up, 'failedWhileAsked' => $failed, 'upAfterLeave' => $left] = $this->scenarios(['upWhileAsked', 'failedWhileAsked', 'upAfterLeave']);

        self::assertSame(['open' => true, 'visits' => 0], $up['oneLeft']);
        self::assertSame(
            ['open' => false, 'visits' => [['url' => 'https://example.test/en/next', 'action' => null]], 'stopped' => 0],
            $up['end'],
            'Nothing left to ask: the page that was tapped opens',
        );

        self::assertSame(['open' => false, 'visits' => 0, 'summary' => '0 of 1 uploaded, 1 failed', 'retry' => true], $failed['failed']);
        self::assertFalse($failed['nextLinkStopped']);

        $chosen = ['visits' => ['https://example.test/en/next'], 'summary' => '1 of 1 uploaded', 'show' => true];
        self::assertSame(['web' => $chosen, 'app' => $chosen], $left, 'After "Leave" the photos page never loads in place of the chosen one');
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
