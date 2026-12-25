<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The organiser page with a night whose results are published but empty (a night that did not take place): the teams
 * of that night wait (styled, not missed), the night is named as "waiting", and the organiser is told to switch off the
 * week if it did not take place.
 */
final class ManageLeagueWaitingNightTest extends WebTestCase
{
    public function testAPublishedNightWithoutResultsIsWaitingAndOffersToSwitchOffTheWeek(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $round = LeagueFixture::round('b', 'relaxed', 4);
        $database->executeStatement('UPDATE competition_team SET result_entered_at = NULL WHERE round_id = :round', ['round' => $round]);
        $database->executeStatement('UPDATE competition_participant_round SET result_entered_at = NULL WHERE round_id = :round', ['round' => $round]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();

        self::assertCount(1, $page->filter('[data-league-warnings] [data-league-warning="waiting_for_night"] .mng-row-icon .own-icon'));
        $empty = $page->filter(sprintf('[data-league-warnings] [data-league-published-empty="%s"]', $round));
        self::assertCount(1, $empty);
        self::assertStringContainsString('Switch off', $empty->text());

        // Night Owls play venue B, Relaxed: their week 4 waits
        $cell = $page->filter(sprintf('[data-league-row="%s"] [data-league-cell="waiting"]', LeagueFixture::ENTRANT_NIGHT_OWLS));
        self::assertCount(1, $cell);
        self::assertCount(1, $cell->filter('[data-league-cell-waiting]'));
        // The clock has its line in the key of that table alone
        self::assertSame(['= not recorded yet'], $page->filter('[data-league-legend] [data-league-legend-line="waiting"]')->each(static fn (Crawler $line): string => $line->text()));
    }

    public function testADraftEventIsOneNotPublicWarningWithItsCountOfNights(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => LeagueFixture::VENUE_B]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();

        // Ten nights of venue B, one line naming the event - not a line per night
        $notPublic = $page->filter('[data-league-warnings] [data-league-warning="round_not_public"]');
        self::assertCount(1, $notPublic);
        self::assertSame(LeagueFixture::VENUE_B, $notPublic->attr('data-league-event-not-public'));
        self::assertStringContainsString('(10 nights)', $notPublic->text());
    }
}
