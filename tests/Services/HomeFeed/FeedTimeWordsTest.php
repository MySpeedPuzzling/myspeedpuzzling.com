<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\HomeFeed;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\HomeFeed\FeedTimeWords;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

final class FeedTimeWordsTest extends KernelTestCase
{
    /**
     * The "Last solved" tile of the player card is about eleven Latin letters wide on a small phone and has one line
     */
    #[DataProvider('locales')]
    public function testTheStampOfACardTileIsShortInEveryLanguage(string $locale, string $hours, string $otherYear): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);
        $words = self::getContainer()->get(FeedTimeWords::class);
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);

        self::assertSame($hours, $words->stamp($now->modify('-17 hours'), monthInAnotherYear: true)['text']);
        self::assertSame($otherYear, $words->stamp(new DateTimeImmutable('2025-11-18 12:00:00'), monthInAnotherYear: true)['text']);
        // This year: the day, like in the feed
        $september = new DateTimeImmutable('2026-09-08 12:00:00');
        self::assertSame($words->stamp($september)['text'], $words->stamp($september, monthInAnotherYear: true)['text']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function locales(): iterable
    {
        yield 'cs' => ['cs', '17 h', '11/2025'];
        yield 'de' => ['de', '17 Std.', '11/2025'];
        yield 'en' => ['en', '17 h', '11/2025'];
        yield 'es' => ['es', '17 h', '11/2025'];
        yield 'fr' => ['fr', '17 h', '11/2025'];
        yield 'ja' => ['ja', '17時間', '2025/11'];
    }
}
