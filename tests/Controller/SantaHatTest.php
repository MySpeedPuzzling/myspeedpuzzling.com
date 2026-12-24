<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The header's logo wears a Santa hat until 6 January 2027 and takes it off by itself (SantaHatTwigExtension).
 */
final class SantaHatTest extends WebTestCase
{
    /**
     * @return iterable<array{string, int}>
     */
    public static function days(): iterable
    {
        yield ['2026-12-23 23:59:59', 0];
        yield ['2026-12-24 00:00:00', 2];
        yield ['2027-01-06 23:59:59', 2];
        yield ['2027-01-07 00:00:00', 0];
        yield ['2027-12-24 12:00:00', 0];
    }

    #[DataProvider('days')]
    public function testTheHat(string $now, int $hats): void
    {
        $browser = self::createClient();
        self::getContainer()->set(ClockInterface::class, new MockClock(new DateTimeImmutable($now)));

        $crawler = $browser->request('GET', '/en/faq');

        self::assertResponseIsSuccessful();
        // One logo for a computer, one for a phone
        self::assertCount($hats, $crawler->filter('header .navbar-brand > .santa-hat'));
        self::assertCount(2, $crawler->filter('header .navbar-brand > img[src*="speedpuzzling-logo.svg"]'));
    }
}
