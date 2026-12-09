<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The scheduled start of the round stopwatch ("Start in 10 s", "Start at a set time", "Cancel the start") is for every
 * organiser of the event (COMPETITION_EDIT) - the flag ONLINE_ROUNDS_FOR_ORGANISERS that held it back was retired
 * 2026-12-09 (docs/features/online-competitions/join-link.md D1). A player without COMPETITION_EDIT is refused.
 */
final class ScheduledStartAccessTest extends WebTestCase
{
    private const string ROUND = OfficialResultsFixture::ROUND_GROUP_A;
    // The Results Cup's organiser - not an admin
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string MANAGE = '/en/manage-round-stopwatch/' . self::ROUND;
    private const string SCHEDULE = '/en/round-stopwatch/' . self::ROUND . '/schedule';
    private const string CANCEL = '/en/round-stopwatch/' . self::ROUND . '/cancel';

    public function testAnOrganiserSchedulesAndCancelsTheStart(): void
    {
        $browser = $this->browser(self::ORGANISER);

        $page = $browser->request('GET', self::MANAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(3, self::scheduling($page), '"Start in 10 s", "Start at a set time", "Cancel the start"');
        // Start, Stop and Reset as before
        self::assertCount(1, $page->filter('form[action="/en/start-round-stopwatch/' . self::ROUND . '"]'));
        self::assertCount(1, $page->filter('form[action="/en/stop-round-stopwatch/' . self::ROUND . '"]'));
        self::assertCount(1, $page->filter('form[action="/en/reset-round-stopwatch/' . self::ROUND . '"]'));

        $browser->request('POST', self::SCHEDULE, ['_token' => 'csrf-token', 'countdown' => '10'], [], ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects(self::MANAGE);
        self::assertSame('scheduled', $this->stopwatchStatus());

        $browser->request('POST', self::CANCEL, ['_token' => 'csrf-token'], [], ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects(self::MANAGE);
        self::assertNull($this->stopwatchStatus());
    }

    public function testAdminsSchedule(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);

        $page = $browser->request('GET', self::MANAGE);
        self::assertCount(3, self::scheduling($page));

        $browser->request('POST', self::SCHEDULE, ['_token' => 'csrf-token', 'countdown' => '10'], [], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertSame('scheduled', $this->stopwatchStatus());
    }

    public function testAPlayerWithoutCompetitionEditIsRefused(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', self::MANAGE);
        self::assertResponseStatusCodeSame(403);

        foreach ([self::SCHEDULE, self::CANCEL] as $url) {
            $browser->request('POST', $url, ['_token' => 'csrf-token', 'countdown' => '10'], [], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json']);

            self::assertResponseStatusCodeSame(403);
        }

        self::assertNull($this->stopwatchStatus());
    }

    private function browser(string $player): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    /**
     * The scheduling forms on the control page - "Start in 10 s" and "Start at a set time" post to schedule, "Cancel the
     * start" to cancel.
     */
    private static function scheduling(Crawler $page): Crawler
    {
        return $page->filter('form[action="' . self::SCHEDULE . '"], form[action="' . self::CANCEL . '"]');
    }

    private function stopwatchStatus(): mixed
    {
        $status = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT stopwatch_status FROM competition_round WHERE id = :id',
            ['id' => self::ROUND],
        );

        return $status === false ? null : $status;
    }
}
