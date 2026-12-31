<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Remember my filters" for a page the browser loads itself (assets/remembered_cookie.js, docs/design-system/filters.md): the cookie is a copy
 * of the entry, goes only to the list's own address, never holds anything private, and is gone once nobody is signed in.
 */
final class RememberedCookieScriptTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $facts;

    public static function setUpBeforeClass(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/remembered-cookie-harness.mjs']);
        $process->mustRun();

        // @phpstan-ignore assign.propertyType
        self::$facts = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testARequestCarriesOnlyWhatIsForItsPage(): void
    {
        self::assertSame([
            '/en/puzzle' => ['msp_kept_puzzles'],
            // Everything below a path has its cookie: the one place with two
            '/en/puzzle/018d' => ['msp_kept_times', 'msp_kept_puzzles'],
            '/en/puzzle-brands' => [],
            '/en/ladder/achievement-points' => ['msp_kept_achievement_points'],
            '/en/ladder/solo/500-pieces' => ['msp_kept_records'],
            '/en/records' => ['msp_kept_records'],
            '/en/home' => [],
        ], self::$facts['sent']);
        self::assertSame(['chosen' => 'period=month', 'seen' => ['newest' => '', 'rows' => 0], 'player' => '018d0000-0000-0000-0000-00000000ada1', 'again' => false], self::$facts['entry']);
        self::assertSame(['days' => 180, 'secure' => true, 'sameSite' => 'lax'], self::$facts['how'], 'As the privacy page says');
    }

    public function testNothingPrivateAndNothingLongStandsInOneAndTheOneBeforeIsGone(): void
    {
        self::assertSame(['collection' => 1, 'fromACollection' => 1, 'tooLong' => 1, 'cleared' => 1, 'off' => []], self::$facts['refused']);
    }

    public function testItChangesInTheSameBreathAsTheEntry(): void
    {
        self::assertSame([
            // true: the page is open, so the next request is a page loaded again and no new visit
            'open' => ['condition=new', true],
            'changed' => ['condition=like_new', true],
            'cleared' => null,
            'again' => ['sort=price_asc', true],
            'inTheBackground' => ['sort=price_asc', false],
            'back' => ['sort=price_asc', true],
            'left' => ['sort=price_asc', false],
            'off' => null,
            'on' => ['sort=price_asc', true],
            'language' => [[], ['condition=new', true]],
        ], self::$facts['page']);
    }

    public function testASharedComputerKeepsNoneAfterTheSignOut(): void
    {
        self::assertSame(['msp_kept_achievement_points /en/ladder/achievement-points', 'msp_kept_marketplace /en/marketplace', 'msp_kept_times /en/puzzle/'], self::$facts['signedIn']);
        self::assertSame(['cookies' => [], 'entriesStay' => true], self::$facts['signedOut']);
    }
}
