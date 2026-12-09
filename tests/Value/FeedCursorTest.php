<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\FeedCursor;
use SpeedPuzzling\Web\Value\FeedFinishesFrom;
use SpeedPuzzling\Web\Value\FeedPieceBucket;

final class FeedCursorTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $cursor = new FeedCursor(new DateTimeImmutable('2026-10-14 11:05:00.123456', new DateTimeZone('UTC')), '018d0000-0000-0000-0000-0000000000aa');
        $decoded = FeedCursor::tryFromString($cursor->toString());

        self::assertNotNull($decoded);
        self::assertSame('2026-10-14 11:05:00.123456', $decoded->sqlTimestamp());
        self::assertSame('018d0000-0000-0000-0000-0000000000aa', $decoded->id);
    }

    public function testThePageMarkTravelsWithTheCursor(): void
    {
        $cursor = new FeedCursor(new DateTimeImmutable('2026-10-14 10:00:00', new DateTimeZone('UTC')), '00000000-0000-0000-0000-000000000000', '019b0000-0000-7000-8000-0000000000ab');
        $decoded = FeedCursor::tryFromString($cursor->toString());

        self::assertNotNull($decoded);
        self::assertSame('019b0000-0000-7000-8000-0000000000ab', $decoded->pageMark);
        self::assertNull(FeedCursor::tryFromString(rtrim(strtr(base64_encode('2026-10-14 10:00:00.000000|018d0000-0000-0000-0000-0000000000aa|nope'), '+/', '-_'), '=')));
        self::assertNull(FeedCursor::tryFromString((string) json_encode(['a'])), 'Garbage');
    }

    public function testGarbageIsNoCursor(): void
    {
        foreach (['', 'garbage', base64_encode('2026-10-14|not-a-uuid'), base64_encode('nope|018d0000-0000-0000-0000-0000000000aa'), null, 42, str_repeat('a', 500)] as $value) {
            self::assertNull(FeedCursor::tryFromString($value));
        }
    }

    public function testFinishesFromStepsDown(): void
    {
        self::assertSame(FeedFinishesFrom::MyCountry, FeedFinishesFrom::Everyone->stepDown(true));
        self::assertSame(FeedFinishesFrom::Following, FeedFinishesFrom::Everyone->stepDown(false));
        self::assertSame(FeedFinishesFrom::Following, FeedFinishesFrom::MyCountry->stepDown(true));
    }

    public function testEveryPieceCountHasOneBucket(): void
    {
        self::assertSame(FeedPieceBucket::Under500, FeedPieceBucket::of(499));
        self::assertSame(FeedPieceBucket::From500, FeedPieceBucket::of(500));
        self::assertSame(FeedPieceBucket::From1000, FeedPieceBucket::of(1499));
        self::assertSame(FeedPieceBucket::From1500, FeedPieceBucket::of(1500));
    }
}
