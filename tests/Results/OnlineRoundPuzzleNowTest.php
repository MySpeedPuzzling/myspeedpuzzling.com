<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Results;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\OnlineRoundPuzzleNow;

/**
 * The participant page's state hash (join-link.md §3.5): the clock's own while nothing is shown or held back, else it
 * follows what is held back and what the page shows - never anything still hidden (a held name has no puzzle to fold)
 */
final class OnlineRoundPuzzleNowTest extends TestCase
{
    private const string CLOCK = 'abcdef012345';

    public function testNothingShownNorHeldBackKeepsTheClocksOwnHash(): void
    {
        self::assertSame(self::CLOCK, OnlineRoundPuzzleNow::nothing()->stateHash(self::CLOCK));
    }

    public function testAShownPuzzleIsInTheHashSoASwapChangesIt(): void
    {
        $shown = self::shown('Sunset', 500, null)->stateHash(self::CLOCK);

        self::assertNotSame(self::CLOCK, $shown);
        self::assertSame($shown, self::shown('Sunset', 500, null)->stateHash(self::CLOCK), 'the same puzzle, the same hash');
        self::assertNotSame($shown, self::shown('Lighthouse', 500, null)->stateHash(self::CLOCK), 'another name');
        self::assertNotSame($shown, self::shown('Sunset', 1000, null)->stateHash(self::CLOCK), 'other pieces');
        self::assertNotSame($shown, self::shown('Sunset', 500, 'https://img.example/p.jpg')->stateHash(self::CLOCK), 'the picture out');
        self::assertNotSame($shown, self::shown('Sunset', 500, null)->stateHash('0123456789ab'), 'another clock');
    }

    public function testAHeldNameHashesNoPuzzle(): void
    {
        $held = new OnlineRoundPuzzleNow(puzzle: null, heldBack: OnlineRoundPuzzleNow::HELD_NAME, revealsAtMs: null);

        self::assertSame(
            substr(sha1(json_encode([self::CLOCK, 'puzzle', 'name'], JSON_THROW_ON_ERROR)), 0, 12),
            $held->stateHash(self::CLOCK),
        );
    }

    /**
     * "Secret puzzle · 500 pieces": the piece count a held name shows is in the hash (another count = phones fetch), and
     * nothing else of the puzzle could be
     */
    public function testAHeldNameHashesItsPieceCountOnly(): void
    {
        $held = static fn (null|int $pieces): string => new OnlineRoundPuzzleNow(puzzle: null, heldBack: OnlineRoundPuzzleNow::HELD_NAME, revealsAtMs: null, hiddenPieces: $pieces)->stateHash(self::CLOCK);

        self::assertSame(
            substr(sha1(json_encode([self::CLOCK, 'puzzle', 'name', ['pieces', 500]], JSON_THROW_ON_ERROR)), 0, 12),
            $held(500),
        );
        self::assertNotSame($held(500), $held(1000), 'another count, another hash');
        self::assertNotSame($held(500), $held(null), 'a count known or not');
    }

    private static function shown(string $name, int $pieces, null|string $imageUrl): OnlineRoundPuzzleNow
    {
        return new OnlineRoundPuzzleNow(
            puzzle: ['name' => $name, 'brand' => 'Trefl', 'pieces' => $pieces, 'imageUrl' => $imageUrl],
            heldBack: null,
            revealsAtMs: null,
        );
    }
}
