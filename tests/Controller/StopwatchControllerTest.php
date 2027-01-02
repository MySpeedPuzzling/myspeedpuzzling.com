<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StopwatchControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/stopwatch');
        $this->assertResponseRedirects();
    }

    public function testLoggedInUserIsRedirectedToActiveStopwatch(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/stopwatch');
        $this->assertResponseRedirects();
    }

    public function testNonExistentStopwatchRedirectsInsteadOf404(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // A valid UUID that doesn't exist should redirect, not 404
        $browser->request('GET', '/en/stopwatch/018d000d-0000-0000-0000-999999999999');
        $this->assertResponseRedirects('/en/stopwatch');
    }

    public function testInvalidUuidRedirectsInsteadOf404(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/stopwatch/not-a-valid-uuid');
        $this->assertResponseRedirects('/en/stopwatch');
    }

    public function testAnotherPlayersStopwatchIsNotShown(): void
    {
        $browser = self::createClient();
        // PLAYER_ADMIN has no stopwatch of their own; STOPWATCH_PAUSED (named, with a puzzle) is PLAYER_REGULAR's
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED);
        $this->assertResponseRedirects('/en/stopwatch');

        // Nor pre-filled into the save form
        $browser->request('GET', '/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testExistingStopwatchReturns200(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $browser->getCrawler()->filter('h1'), 'The page has a name of its own, on the web only for screen readers and search');
    }

    public function testKeyboardHintNamesSpaceAndEnter(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED);
        $this->assertResponseIsSuccessful();

        $keys = $crawler->filter('.stopwatch-keyboard-hint kbd')->each(static fn ($kbd): string => $kbd->text());
        self::assertSame(['Space', 'Enter'], $keys);
    }

    public function testPuzzleStopwatchPageReturns200(): void
    {
        $browser = self::createClient();
        // Use PLAYER_ADMIN who has no running stopwatches (no redirect)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_500_01);
        $this->assertResponseIsSuccessful();
    }

    /**
     * One render of each stopwatch of the fixture player: the title, "Which puzzle is this?" and the shelf
     */
    public function testTitlePuzzleRowAndShelf(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // Stopped, with a puzzle: its title is the puzzle's name, which can be changed
        $crawler = $browser->request('GET', '/en/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED);
        $this->assertResponseIsSuccessful();
        self::assertSame('1', $crawler->filter('[data-controller="stopwatch"]')->attr('data-stopwatch-lap-count-value'));
        $title = trim($crawler->filter('[data-stopwatch-target="titleText"]')->text());
        self::assertNotSame('', $title);
        self::assertStringNotContainsString('Stopwatch ·', $title);
        self::assertCount(1, $crawler->filter('.stopwatch-puzzle-change'));
        self::assertCount(0, $crawler->filter('[data-stopwatch-target="puzzleAsk"]'));
        // The measured time is gone after Reset: it asks first, on the web as in the apps
        $reset = $crawler->filter('[data-action="stopwatch#reset"]');
        self::assertSame(['Reset this stopwatch? Its time is lost.', 'Reset'], [$reset->attr('data-stopwatch-confirm-param'), $reset->attr('data-native-confirm-button')]);
        // One block above the clock in every state: there, not fresh, the title a heading with its rename words
        $header = $crawler->filter('[data-stopwatch-target="header"]');
        self::assertStringNotContainsString('d-none', (string) $header->attr('class'));
        self::assertStringNotContainsString('is-fresh', (string) $header->attr('class'));
        self::assertCount(1, $header->filter('h2 button.stopwatch-title .visually-hidden'));
        self::assertStringNotContainsString('d-none', (string) $crawler->filter('[data-stopwatch-target="puzzleChange"]')->attr('class'));

        // The shelf: the running one, named by the day it started, no Continue (it runs), asked about before a switch
        $runningRow = $crawler->filter('[data-stopwatch-shelf-id="' . StopwatchFixture::STOPWATCH_RUNNING . '"]');
        self::assertCount(1, $runningRow);
        self::assertSame('1', $runningRow->attr('data-stopwatch-shelf-running'));
        self::assertStringStartsWith('Stopwatch ·', (string) $runningRow->attr('data-stopwatch-shelf-title'));
        self::assertStringContainsString('d-none', (string) $runningRow->filter('[data-action="stopwatch#continueOther"]')->attr('class'));
        // …but its Stop, named after it
        $stop = $runningRow->filter('[data-action="stopwatch#stopOther"]');
        self::assertStringNotContainsString('d-none', (string) $stop->attr('class'));
        self::assertStringStartsWith('Stop “Stopwatch ·', (string) $stop->attr('aria-label'));
        self::assertStringStartsWith('Delete “', (string) $runningRow->filter('[data-action="stopwatch#deleteOther"]')->attr('aria-label'));
        self::assertCount(1, $runningRow->filter('.stopwatch-shelf-status.is-running'));
        self::assertSame('1', $runningRow->attr('data-stopwatch-shelf-lap-count'));
        self::assertNotEmpty($runningRow->attr('data-stopwatch-shelf-last-start'));
        self::assertCount(1, $crawler->filter('[data-stopwatch-target="switchDialog"]'));
        self::assertCount(1, $crawler->filter('a[href="/en/stopwatch?new=1"] .bi-plus-lg'));
        // The dialog's words are set when it asks (they name the stopwatch that goes on)
        self::assertCount(1, $crawler->filter('[data-stopwatch-target="switchText"]'));
        self::assertCount(1, $crawler->filter('[data-stopwatch-target="switchPauseBtn"]'));
        // The status line: the countdown is not live, a separate region announces each change once
        self::assertNull($crawler->filter('[data-stopwatch-target="syncStatus"]')->attr('aria-live'));
        self::assertSame('polite', $crawler->filter('[data-stopwatch-target="syncAnnounce"]')->attr('aria-live'));
        self::assertStringContainsString('this device', (string) $crawler->filter('[data-controller="stopwatch"]')->attr('data-stopwatch-label-sync-offline-value'));
        // The picker: a sheet on a phone's web (the Android app's full-screen dialog is is_android())
        self::assertCount(1, $crawler->filter('#stopwatch-puzzle-picker .modal-dialog.modal-sheet-sm-down'));

        // Not in the database: name the stopwatch instead, right from the picker
        $nameInstead = $crawler->filter('#stopwatch-puzzle-picker [data-action="stopwatch#nameInstead"]');
        self::assertSame('Name the stopwatch', trim($nameInstead->text()));

        // Running, no puzzle: only the small link while the clock runs, the row after Stop is there but hidden
        $crawler = $browser->request('GET', '/en/stopwatch/' . StopwatchFixture::STOPWATCH_RUNNING);
        $this->assertResponseIsSuccessful();
        self::assertStringStartsWith('Stopwatch ·', trim($crawler->filter('[data-stopwatch-target="titleText"]')->text()));
        self::assertStringNotContainsString('d-none', (string) $crawler->filter('[data-stopwatch-target="pickCompact"]')->attr('class'));
        self::assertStringContainsString('d-none', (string) $crawler->filter('[data-stopwatch-target="puzzleAsk"]')->attr('class'));

        // …and the paused one on its shelf: its puzzle, Continue
        $pausedRow = $crawler->filter('[data-stopwatch-shelf-id="' . StopwatchFixture::STOPWATCH_PAUSED . '"]');
        self::assertSame('0', $pausedRow->attr('data-stopwatch-shelf-running'));
        self::assertCount(1, $pausedRow->filter('[data-action="stopwatch#continueOther"]'));
        self::assertCount(1, $pausedRow->filter('img.stopwatch-puzzle-thumb, .stopwatch-puzzle-thumb-empty'));
    }

    public function testNewStopwatchWhileAnotherRuns(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // "New stopwatch" shows a fresh one instead of the running one
        $crawler = $browser->request('GET', '/en/stopwatch?new=1');
        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString('d-none', (string) $crawler->filter('[data-stopwatch-target="startBtn"]')->attr('class'));
        self::assertCount(2, $crawler->filter('[data-stopwatch-shelf-id]'));
        // What the apps' large clock hangs on (_stopwatch.scss); the lower one is for "Each their own time"
        self::assertCount(1, $crawler->filter('.stopwatch-page--clock:not(.stopwatch-page--party)'));
        // The block above the clock is there before Start too (Start must not push the clock down), without the pencil
        $header = $crawler->filter('[data-stopwatch-target="header"]');
        self::assertStringNotContainsString('d-none', (string) $header->attr('class'));
        self::assertStringContainsString('is-fresh', (string) $header->attr('class'));
        self::assertStringStartsWith('Stopwatch ·', trim($crawler->filter('[data-stopwatch-target="titleText"]')->text()));

        // Another puzzle's stopwatch, too - the running one is for no puzzle
        $crawler = $browser->request('GET', '/en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_500_02);
        $this->assertResponseIsSuccessful();
        // Before Start the puzzle is in the same block (its picture, its name) and can be changed
        $header = $crawler->filter('[data-stopwatch-target="header"]');
        self::assertCount(1, $header->filter('img.stopwatch-puzzle-thumb'));
        self::assertStringNotContainsString('d-none', (string) $crawler->filter('[data-stopwatch-target="puzzleChange"]')->attr('class'));

        // The Android app: the picker is Material's full-screen dialog (× first in its bar)
        $crawler = $browser->request('GET', '/en/stopwatch?new=1', server: [
            'HTTP_USER_AGENT' => 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36',
        ]);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#stopwatch-puzzle-picker .modal-dialog.modal-fullscreen .modal-header > .btn-close:first-child'));
        self::assertCount(0, $crawler->filter('#stopwatch-puzzle-picker .modal-sheet-sm-down'));
        self::assertStringContainsString('this device', (string) $crawler->filter('[data-controller="stopwatch"]')->attr('data-stopwatch-label-sync-offline-value'));

        // The iOS app: its own bottom sheet (_native-app.scss sizes it above the keyboard) - no class of ours over it
        $crawler = $browser->request('GET', '/en/stopwatch?new=1', server: [
            'HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.2.1; build/1600; Hotwire Native iOS; Turbo Native iOS; bridge-components: []; Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148',
        ]);
        $this->assertResponseIsSuccessful();
        self::assertSame('modal-dialog', trim((string) $crawler->filter('#stopwatch-puzzle-picker .modal-dialog')->attr('class')));
    }
}
