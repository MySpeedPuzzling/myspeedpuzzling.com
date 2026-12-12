<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A scroll lock on <body> (Bootstrap's modal / offcanvas: inline `overflow: hidden`) that no open overlay owns any more
 * never stays: taken off the live page when a page is put in place, refreshed, shown again or a stream was rendered,
 * and never kept in the apps' copy of a page for Back - that copy brought the lock back with every Back while a tab
 * switch kept the same document (Android "Page does not scroll", round two 2026-12-12,
 * docs/features/mobile-apps/crash-reporting.md). Runs Bootstrap's real Offcanvas and Modal, assets/stale_scroll_lock.js
 * and assets/native_page_cache.js in jsdom (tests/stale-scroll-lock-harness.mjs).
 */
final class StaleScrollLockScriptTest extends TestCase
{
    public function testTheCopyKeptForBackNeverCarriesALockNothingOwns(): void
    {
        $facts = $this->scenario('copyCarriesNoLock');

        self::assertTrue($facts['kept']);
        self::assertNull($facts['copyStyle']);
        // The live page is the safety net's (turbo:render & co.), the copy is cleaned on its own
        self::assertTrue($facts['liveStillLocked']);
    }

    public function testAnOpenSheetKeepsItsLockAndItsPageIsNotKept(): void
    {
        $facts = $this->scenario('openSheetKeepsItsLock');

        self::assertTrue($facts['lockedOpen']);
        self::assertFalse($facts['kept']);
        self::assertTrue($facts['lockedAfterEvents']);
    }

    public function testTheSheetsOwnCloseTakesItsLockOff(): void
    {
        self::assertFalse($this->scenario('sheetClosedNormally')['locked']);
    }

    public function testASheetReplacedWhileOpenLeavesNoLock(): void
    {
        $facts = $this->scenario('sheetReplacedWhileOpen');

        self::assertTrue($facts['lockedOpen']);
        self::assertFalse($facts['lockedAfter']);
        self::assertNull($facts['style']);
        self::assertSame(['kept' => true, 'copyStyle' => null, 'copyModalOpen' => false], $facts['copy']);
    }

    public function testAModalReplacedWhileOpenKeepsItsLockUnderItsBackdropOnly(): void
    {
        $facts = $this->scenario('modalReplacedWhileOpen');

        self::assertTrue($facts['openBefore']);
        self::assertSame(['backdrops' => 1, 'locked' => true], $facts['underBackdrop']);
        self::assertFalse($facts['modalOpen']);
        self::assertFalse($facts['lockedAfter']);
    }

    public function testALockLeftOnTheLivePageGoesWithTheNextRenderRefreshOrShowing(): void
    {
        self::assertSame(
            ['turbo:render' => false, 'turbo:load' => false, 'msp:page-refreshed' => false, 'msp:shown-again' => false],
            $this->scenario('liveLockSwept'),
        );
    }

    public function testBootstrapsCopiesOfTheStylesBeforeArePutBack(): void
    {
        $facts = $this->scenario('bootstrapCopiesRestored');

        self::assertTrue($facts['released']);
        self::assertSame('auto', $facts['overflow']);
        self::assertSame('red', $facts['color']);
        self::assertFalse($facts['copyAttribute']);
        self::assertSame('4px', $facts['barPadding']);
        self::assertFalse($facts['again']);
    }

    public function testTheSiteSearchKeepsItsOwnLock(): void
    {
        self::assertSame(['locked' => true, 'fading' => true], $this->scenario('searchKeepsItsLock'));
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $name): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/stale-scroll-lock-harness.mjs']);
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
