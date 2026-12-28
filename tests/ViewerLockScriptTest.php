<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A picture viewer (lightGallery) still open when its page goes never leaves its scroll lock - `lg-on` on <html>,
 * `overflow: hidden` - on the next page: Turbo replaces <body>, never <html>, and the apps keep one document per tab, so
 * every later page of that tab stayed put under the finger while its buttons worked (Android tester reports
 * 2026-12-09/10, docs/features/mobile-apps/crash-reporting.md "Page does not scroll"). Runs
 * assets/controllers/gallery_controller.js, assets/viewer_lock.js and the Android `overlay` bridge component
 * (assets/controllers/native_overlay_controller.js, bridge library stubbed) in jsdom (tests/viewer-lock-harness.mjs).
 */
final class ViewerLockScriptTest extends TestCase
{
    public function testLeavingThePageWithThePictureOpenLeavesNoLock(): void
    {
        $facts = $this->scenario('pageLeftWithViewerOpen');

        self::assertTrue($facts['openBefore']);
        self::assertFalse($facts['lockedAfter']);
    }

    public function testTheGalleryClosesItsViewerWhenItsPageGoes(): void
    {
        $gone = $this->scenario('disconnectClosesViewer');
        self::assertTrue($gone['openBefore']);
        self::assertFalse($gone['lockedAfter']);

        // Turbo keeps a copy of the page for Back: never one with the viewer frozen open
        $cached = $this->scenario('beforeCacheClosesViewer');
        self::assertFalse($cached['lockedAfter']);
        self::assertSame(0, $cached['shown']);
    }

    public function testAndroidBackClosesThePicture(): void
    {
        self::assertFalse($this->scenario('closeRequestClosesViewer')['lockedAfter']);
    }

    public function testALockNoShownViewerOwnsIsTakenOffAndAnOpenViewerKeepsIt(): void
    {
        $facts = $this->scenario('staleLockSwept');

        self::assertTrue($facts['releasedAlone']);
        self::assertFalse($facts['lockedAfterRelease']);
        self::assertFalse($facts['releasedWhileOpen']);
        self::assertTrue($facts['lockedWhileOpen']);
        self::assertFalse($facts['lockedAfterRender']);
    }

    public function testAndroidBackIsNeverHeldForALockWithoutAViewer(): void
    {
        self::assertFalse($this->scenario('overlayStaleLock')['lastOpen']);
    }

    public function testAndroidBackClosesTheOpenPictureAndIsReleased(): void
    {
        $facts = $this->scenario('overlayAnsweredViewer');

        self::assertTrue($facts['openBefore']);
        self::assertFalse($facts['lockedAfter']);
        self::assertFalse($facts['lastOpen']);
    }

    public function testAViewerNobodyAnswersForNeverMakesBackDead(): void
    {
        $facts = $this->scenario('overlayUnansweredViewer');

        self::assertTrue($facts['openBefore']);
        self::assertFalse($facts['lastOpen']);
    }

    public function testTheViewerOverAModalClosesFirst(): void
    {
        $facts = $this->scenario('overlayViewerOverModal');

        self::assertSame(['locked' => false, 'modal' => true, 'open' => true], $facts['afterFirst']);
        self::assertSame(['modal' => false, 'open' => false], $facts['afterSecond']);
    }

    #[TestWith(['removed'])]
    #[TestWith(['kept'])]
    public function testAClosedDialogReleasesBackAlsoWhenItsScriptTakesItAwayAtOnce(string $dialog): void
    {
        // Opened and closed twice, each said once
        self::assertSame([true, false, true, false], $this->scenario('overlayDialogClosed:' . $dialog)['changes']);
    }

    public function testAWindowIsSaidWhileItStillOpensAndADropdownIsNone(): void
    {
        $said = $this->scenario('overlayWindow')['said'];

        self::assertIsArray($said);
        self::assertCount(7, $said, json_encode($said, JSON_THROW_ON_ERROR));
        self::assertSame([
            'the page' => [false, false],
            'a modal starts to open' => [false, true],
            'it is there' => [true, true],
            'Back closes it, it still fades' => [false, true],
            'it is gone' => [false, false],
            'a dropdown opens' => [true, false],
            'and closes' => [false, false],
        ], array_combine(
            ['the page', 'a modal starts to open', 'it is there', 'Back closes it, it still fades', 'it is gone', 'a dropdown opens', 'and closes'],
            $said,
        ));
    }

    public function testNothingIsBuiltForAPageThatWentWhileTheViewerLoaded(): void
    {
        $facts = $this->scenario('leftWhileLoading');

        self::assertSame(0, $facts['built']);
        self::assertFalse($facts['locked']);
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $name): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/viewer-lock-harness.mjs']);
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
