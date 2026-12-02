<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StartStopwatchControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/start-stopwatch');
        $this->assertResponseRedirects();
    }

    public function testLoggedInUserIsRedirectedToStopwatch(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/start-stopwatch');
        $this->assertResponseRedirects();
    }

    public function testAGetStartsNothingAPostStartsOne(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $connection = $browser->getContainer()->get(Connection::class);
        $count = static function () use ($connection): int {
            $count = $connection->fetchOne('SELECT COUNT(*) FROM stopwatch WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
            self::assertIsNumeric($count);

            return (int) $count;
        };
        $before = $count();

        // Hotwire Native iOS #274 replays a GET link up to three times - a GET must not start a stopwatch
        $browser->request('GET', '/en/start-stopwatch');
        $browser->request('GET', '/en/start-stopwatch');
        self::assertSame($before, $count());

        $browser->request('POST', '/en/start-stopwatch');
        self::assertResponseRedirects();
        self::assertSame($before + 1, $count());
    }
}
