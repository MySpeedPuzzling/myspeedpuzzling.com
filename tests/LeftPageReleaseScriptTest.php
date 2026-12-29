<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Turbo replaces <body> on every visit but the document lives on - in the apps one document per tab for the whole
 * session. Anything still holding an element of a page that went held that whole page: measured 2026-12-12 with the
 * iOS app's user agent, every page visited stayed in memory (950,000 DOM nodes and 54 MB of JS heap after 120 visits,
 * docs/features/mobile-apps/performance.md). Runs assets/left_page_release.js and the controllers that held pages
 * (dynamic modal, toast, tabs, datepicker, gallery) with the real Stimulus, Bootstrap, flatpickr and lightGallery in
 * jsdom (tests/left-page-release-harness.mjs), counting the listeners on window and document.
 */
final class LeftPageReleaseScriptTest extends TestCase
{
    public function testTheDynamicModalLetsGoOfItsPage(): void
    {
        /** @var array{before: array{instance: bool, resize: int}, oldInstance: bool, resizeAfterThreeVisits: int, current: bool} $facts */
        $facts = $this->scenario('dynamicModalDisposed');

        self::assertTrue($facts['before']['instance']);
        self::assertFalse($facts['oldInstance'], 'Bootstrap still holds the modal of a page that went');
        self::assertSame($facts['before']['resize'], $facts['resizeAfterThreeVisits'], 'a resize listener per visit on window');
        self::assertTrue($facts['current']);
    }

    /**
     * Turbo fires turbo:before-render a second time after a redirect, for the address alone: the windows of the page that had
     * just come were disposed, and "Send feedback", messages and edit windows stayed shut until a reload.
     */
    public function testAWindowOpensOnThePageARedirectLedTo(): void
    {
        /** @var array{before: array{instance: bool, resize: int}, renders: list<string>, at: string, instance: bool, leftIsHeld: bool, resize: int, window: ?string, errors: list<string>} $facts */
        $facts = $this->scenario('windowAfterARedirect');

        self::assertSame(['Profile', 'Profile'], $facts['renders'], 'the page, then its address alone');
        self::assertSame('/en/player-profile/1', $facts['at']);
        self::assertTrue($facts['instance'], 'the window of the live page was disposed');
        self::assertSame([], $facts['errors']);
        self::assertSame('Send feedback', $facts['window']);

        // And the page that was left is still let go of
        self::assertTrue($facts['before']['instance']);
        self::assertFalse($facts['leftIsHeld']);
        self::assertSame($facts['before']['resize'], $facts['resize']);
    }

    public function testAWindowOpensAlsoWhenItsInstanceWasDisposed(): void
    {
        self::assertTrue($this->scenario('windowWithADisposedInstance')['open']);
    }

    public function testBootstrapInstancesOfAPageThatWentAreDisposedAfterTheWait(): void
    {
        $facts = $this->scenario('bootstrapSweep');

        self::assertTrue($facts['keptOnMorph'], 'a morph keeps the page - and its dropdown');
        self::assertTrue($facts['beforeWait'], 'disposed before a transition of the page that went could end');
        self::assertFalse($facts['afterWait']);
    }

    public function testAWindowJustOpeningWhenItsPageGoesStaysOffTheNextPage(): void
    {
        $facts = $this->scenario('modalOpeningWhenThePageGoes');

        self::assertTrue($facts['notShownYet'], 'the scenario must reach the moment while only the grey fades in');
        self::assertFalse($facts['onTheNextPage'], 'Bootstrap appended the window to the next page');
        self::assertFalse($facts['afterWait']);
        self::assertSame([], $facts['errors']);
    }

    public function testAWindowStillClosingWhenItsPageGoesThrowsNothing(): void
    {
        $facts = $this->scenario('modalClosingWhenThePageGoes');

        self::assertTrue($facts['greyFading'], 'the scenario must reach the moment between the window and the grey behind it');
        self::assertTrue($facts['beforeWait'], 'disposed while the grey behind the window still fades');
        self::assertFalse($facts['afterWait']);
        self::assertSame([], $facts['errors']);
    }

    public function testTheComparisonsSheetsGoWithoutAnErrorInTheConsole(): void
    {
        $facts = $this->scenario('comparisonSheetsLetGo');

        self::assertSame(2, $facts['before']);
        self::assertSame(0, $facts['after']);
        self::assertSame([], $facts['errors']);
    }

    public function testACopyNeverShownLetsGoOfItsPicturesWithoutFetchingAnything(): void
    {
        $facts = $this->scenario('picturesReleased');

        self::assertTrue($facts['leftWhole'], 'a page that went is let go of by Chromium itself - taking srcset off fetches the 1x file');
        self::assertSame(3, $facts['changed']);
        self::assertSame([], $facts['responsive']);
        self::assertSame([], $facts['source']);
        self::assertSame('/a.webp', $facts['plainSrc']);
        self::assertTrue($facts['responsiveSrc'], 'src must point at the empty picture: the plain src is fetched, no src keeps the picture');
        self::assertTrue($facts['inPictureSrc'], 'the <picture> fallback would be fetched');
        self::assertTrue($facts['shownPage'], 'the page on screen keeps its pictures as they are');
        self::assertSame(0, $facts['changedWhenNothing']);
    }

    public function testDisposingAModalOfThePageThatWentLeavesTheLiveModalItsResizeHandler(): void
    {
        $facts = $this->scenario('liveModalKeepsItsResize');

        self::assertSame(1, $facts['withOld']);
        self::assertFalse($facts['oldInstance']);
        self::assertTrue($facts['live']);
        self::assertSame(1, $facts['resize'], 'Modal.dispose() took the live modal\'s resize handler off window');
    }

    public function testOneToastListenerAndOneToastWhateverThePagesBefore(): void
    {
        $facts = $this->scenario('toastListener');

        self::assertSame(1, $facts['listeners']);
        self::assertSame(1, $facts['shownOnPage']);
    }

    public function testDatePickersGoWithTheirFieldAndAModalLeavesThePagesPickers(): void
    {
        $facts = $this->scenario('datepickerDestroyed');

        self::assertTrue($facts['built']);
        self::assertSame(['resize' => 1, 'focus' => 1], $facts['whileShown']);
        self::assertTrue($facts['pageFieldAfterModal'], 'a modal\'s datepicker going took the page\'s picker with it');
        self::assertSame(['resize' => 0, 'focus' => 0, 'touchstart' => 0], $facts['afterLeaving']);
    }

    public function testThePictureViewerLeavesNoDocumentListenersBehind(): void
    {
        $facts = $this->scenario('galleryListeners');

        self::assertTrue($facts['built']);
        self::assertSame(0, $facts['fullscreen'], 'lightGallery\'s fullscreen plugin left its document listeners');
        self::assertSame(0, $facts['blank']);
        // Four gallery pages later (the last one without pictures): no more document listeners than while the first was shown
        self::assertLessThanOrEqual(0, $facts['growth'], json_encode($facts['left'], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $name): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/left-page-release-harness.mjs']);
        $process->setInput(json_encode([$name], JSON_THROW_ON_ERROR));
        $process->setTimeout(90);
        $process->mustRun();

        /** @var list<array<string, mixed>> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(1, $results);
        self::assertArrayNotHasKey('crashed', $results[0], json_encode($results[0], JSON_THROW_ON_ERROR));

        return $results[0];
    }
}
