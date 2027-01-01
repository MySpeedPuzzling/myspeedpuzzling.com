<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * docs/features/collections/home-collection/README.md "Photos of your copy" - the real controller of the section
 * (assets/controllers/copy_photos_controller.js, real Stimulus) in jsdom (tests/copy-photos-harness.mjs): several
 * photos picked at once, uploaded in the background and attached one after the other; uploads that outlive a swapped
 * section or a closed sheet; what a failure offers; and the caption and the lightbox by keyboard. What the
 * server answers is CopyPhotosControllersTest; the background upload itself is assets/photo_upload.js (faked here).
 */
final class CopyPhotosScriptTest extends TestCase
{
    public function testSeveralPhotosAreTakenUpToThePlacesLeft(): void
    {
        ['many' => $many] = $this->scenarios(['many']);

        // With the script, the plain form's single required file input takes several
        self::assertSame(['multiple' => true, 'required' => false, 'wrapper' => true], $many['enhanced']);

        // Four photos there, five files picked, one of them no photo: the first two photos go up, each as a tile with
        // a bar, "Add photo" is gone, and what was left out is said
        $upload = static fn (string $name): array => ['name' => $name, 'startUrl' => '/en/photo-upload', 'csrf' => 'start-csrf', 'field' => 'copy_photo'];
        self::assertSame([$upload('a.jpg'), $upload('b.jpg')], $many['uploads']);
        self::assertSame(2, $many['tiles']);
        self::assertTrue($many['addTileHidden']);
        self::assertSame('Only 2 more fit', $many['note']);
        self::assertSame([false, false], array_column(self::list($many['ring']), 'failed'));
        self::assertSame(['true', 'true'], array_column(self::list($many['ring']), 'busy'));
    }

    public function testThePlacesLeftAreSaidWithTheFormOfTheirNumber(): void
    {
        self::assertSame(['Only 1 more fits', 'Only 2 more fit', 'Only 5 more fit'], $this->scenarios(['placesLeft'])['placesLeft']);
    }

    public function testFinishedUploadsAreAttachedOneAfterTheOtherAndSurviveASwappedSection(): void
    {
        ['attachAndSwap' => $swap, 'closeAndReopen' => $reopen] = $this->scenarios(['attachAndSwap', 'closeAndReopen']);

        self::assertSame('40', $swap['progress'], 'The bar follows the upload');
        self::assertSame([true, false], $swap['tabWaits'], 'Closing the tab asks while a photo is on its way, never afterwards');

        // Both finished: ONE attach on its way, with the first token - the second waits for its answer
        self::assertSame(1, self::at($swap, 'first', 'calls'));
        self::assertSame(['_token' => 'csrf', 'photo_token' => 'tok-a'], self::at($swap, 'first', 'body'));
        self::assertSame('text/vnd.turbo-stream.html, text/html', self::at($swap, 'first', 'accept'));

        // Another change swaps the section in meanwhile: both tiles are put back into the new one
        self::assertSame(['tiles' => 2, 'photos' => 1], $swap['afterSwap']);

        // The first answer is in place: its tile is gone, the second attach is sent
        self::assertSame(['calls' => 2, 'token' => 'tok-b', 'tiles' => 1], $swap['second']);
        self::assertSame(['tiles' => 0, 'photos' => 3, 'said' => 'Photo added.', 'addTileHidden' => false], $swap['end']);

        // The sheet closed while uploading and opened again: the tile is back, and the photo is attached all the same
        self::assertSame(['tiles' => 1, 'addTileHidden' => false], $reopen['reopened']);
        self::assertSame(['tok-r'], $reopen['attached']);
        self::assertSame(['tiles' => 0, 'said' => 'Photo added.'], $reopen['end']);
    }

    public function testAPhotoThatFailedIsAskedAboutOnlyWhereItCanBeTriedAgain(): void
    {
        self::assertSame(['beside' => true, 'later' => false], $this->scenarios(['failedAndLeft'])['failedAndLeft']);
    }

    public function testAFailureSaysWhatHappenedAndOffersWhatCanHelp(): void
    {
        ['failures' => $failures] = $this->scenarios(['failures']);

        // A photo the phone can not read: said on its tile at once (no "Try again" - it would not help), reported
        self::assertSame(['failed' => true, 'text' => 'Unreadable', 'retry' => false, 'busy' => 'false'], self::at($failures, 'unreadable', 'last'));
        // ...also one that gives its first byte and no more
        self::assertSame(['empty', 'unreadable'], self::at($failures, 'unreadable', 'reported'));
        self::assertSame('Unreadable', self::at($failures, 'unreadable', 'stuck', 'text'));
        // What goes up is a copy in memory, not the phone's file
        self::assertSame(['another' => true, 'name' => 'a.jpg', 'type' => 'image/jpeg', 'date' => true, 'size' => 10], self::at($failures, 'unreadable', 'copy'));

        // Gave up on the connection: "Try again" resumes the same upload
        self::assertSame(['failed' => true, 'text' => 'Upload failed', 'retry' => true, 'busy' => 'false'], $failures['gaveUp']);
        self::assertSame([3], self::at($failures, 'retried', 'resumed'));
        self::assertSame('true', self::at($failures, 'retried', 'tile', 'busy'));

        // Can not go up in the background: sent as a file to the plain form's route, answered by the section
        self::assertSame(['url' => '/en/your-copy/fail/photos/upload', 'accept' => 'text/vnd.turbo-stream.html, text/html', 'body' => ['_token' => 'csrf', 'photo' => 'file:b.jpg']], $failures['asFile']);
        self::assertSame(['tiles' => 2, 'photos' => 1], $failures['afterFile']);

        // The attach got no answer: "Not saved" + "Try again", which sends the same token again
        self::assertSame(['failed' => true, 'text' => 'Not saved', 'retry' => true, 'busy' => 'false'], $failures['notSaved']);
        self::assertSame(['calls' => 2, 'token' => 'tok-c'], $failures['again']);

        // Still not stored on the server (503): the tile stays, the next try sends the same token once more
        self::assertSame(['failed' => true, 'text' => 'Not saved', 'retry' => true, 'busy' => 'false'], self::at($failures, 'unavailable', 'tile'));
        self::assertNull(self::at($failures, 'unavailable', 'error'), 'The 503 stream is not put in place');
        self::assertSame('tok-c', $failures['third']);

        // Refused (the 7th): the tile goes, the section the stream brought says why
        self::assertSame(['tiles' => 0, 'error' => 'This puzzle has 6 photos already.'], $failures['end']);
        self::assertSame('input', $failures['afterDismiss'], 'A dismissed tile hands focus to "Add photo"');
    }

    public function testMenusCaptionsAndTheLightboxWorkByKeyboardAndEscNeverClosesTheSheet(): void
    {
        ['keyboard' => $keyboard, 'staleUrls' => $stale] = $this->scenarios(['keyboard', 'staleUrls']);

        self::assertSame(['editing' => true, 'focused' => true], $keyboard['editing']);
        self::assertSame(['editing' => false, 'value' => 'Box', 'focused' => 'Photo 1'], $keyboard['cancelled'], 'Esc puts the caption back and focus on its photo');

        self::assertSame(['open' => true, 'src' => 'https://store.test/u0.jpg?X-Amz-Signature=x', 'count' => '1 of 2', 'caption' => 'Box', 'previousHidden' => true], $keyboard['opened']);
        self::assertSame(['src' => 'https://store.test/u1.jpg?X-Amz-Signature=x', 'count' => '2 of 2', 'nextHidden' => true, 'captionHidden' => true], $keyboard['next']);
        self::assertSame(['open' => false, 'focused' => 'Photo 1'], $keyboard['closed']);

        // Esc in the caption and the lightbox never reaches the page - the "Your copy" sheet stays open
        self::assertSame(0, $keyboard['escapesSeenByThePage']);

        // URLs about to expire: the section is read again (a stream) before the photo opens - with the new URL
        self::assertSame([['method' => 'GET', 'accept' => 'text/vnd.turbo-stream.html']], $stale['asked']);
        self::assertSame(['asked' => $stale['asked'], 'open' => true, 'src' => 'https://store.test/fresh0.jpg?X-Amz-Signature=x'], $stale);
    }

    public function testTheLightboxFollowsASwipeOnATouchScreen(): void
    {
        ['swipe' => $swipe] = $this->scenarios(['swipe']);

        // left → 2, left → 3, left past the last → 3, right → 2, short → 2, mouse drag → 2, pinch → 2
        self::assertSame(['1 of 3', '2 of 3', '3 of 3', '3 of 3', '2 of 3', '2 of 3', '2 of 3', '2 of 3'], $swipe['seen']);
        self::assertTrue($swipe['openAfterItsClick'], 'The click a swipe ends with is no tap on the backdrop');
        self::assertTrue($swipe['openAfterShortDown']);
        self::assertTrue($swipe['closed'], 'A swipe down closes it');
    }

    /**
     * @param list<string> $names
     * @return array<string, array<mixed>>
     */
    private function scenarios(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--no-warnings', __DIR__ . '/copy-photos-harness.mjs']);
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
