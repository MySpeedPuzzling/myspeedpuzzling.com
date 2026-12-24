<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class ActivityCalendarControllerTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testAnonymousUserCanAccessPublicPlayerCalendar(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
    }

    public function testAnonymousUserIsRedirectedForPrivatePlayer(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_PRIVATE);

        self::assertResponseRedirects();
    }

    public function testLoggedInVisitorIsRedirectedForPrivatePlayer(): void
    {
        $browser = self::createClient();

        // Not PLAYER_REGULAR: they block PLAYER_PRIVATE (UserBlockFixture), who then does not exist for them

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_PRIVATE);

        self::assertResponseRedirects();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideMalformedQueries(): array
    {
        return [
            'quote after the year' => ["year=2025'"],
            'template injection in month' => ['month=${7*7}&year=2025'],
            'array instead of a value' => ['year[]=2024'],
        ];
    }

    /**
     * A malformed period falls back to the current month like an out-of-range one, instead of a 400.
     */
    #[DataProvider('provideMalformedQueries')]
    public function testMalformedQueryFallsBackToCurrentMonth(string $query): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_REGULAR . '?' . $query);

        self::assertResponseIsSuccessful();
    }

    public function testOwnerCanAccessTheirOwnPrivateCalendar(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_PRIVATE);

        self::assertResponseIsSuccessful();
    }

    /**
     * The same words on everybody's calendar and for every reason (nothing solved, a result without its day, one that waits) -
     * they speak about the calendar and never hint at something hidden
     */
    public function testADayWithoutAPuzzleSaysSo(): void
    {
        $calendar = $this->createLiveComponent('ActivityCalendar', ['playerId' => PlayerFixture::PLAYER_REGULAR, 'year' => 2016, 'month' => 2], self::createClient());
        $calendar->call('selectDay', ['date' => '2016-02-10']);

        self::assertSame('No puzzles in the calendar on this day.', $calendar->render()->crawler()->filter('[data-testid="calendar-day-empty"]')->text());
        self::assertSame('No puzzles in the calendar this month.', $calendar->render()->crawler()->filter('[data-testid="calendar-month-empty"]')->text());
    }
}
