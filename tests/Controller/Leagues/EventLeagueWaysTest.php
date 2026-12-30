<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\AddLeagueManager;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The ways from an event's and a series' organiser pages to their league and to its table, and to the claim slips
 * (docs/features/organizer-pages.md): for whoever may open the league's own page, never on an online event's pages.
 */
final class EventLeagueWaysTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string EVENT = '/en/manage-event/' . LeagueFixture::VENUE_A;
    private const string RESULTS = '/en/manage-event-results/' . LeagueFixture::VENUE_A;
    private const string SERIES = '/en/manage-series/' . LeagueFixture::SERIES_BROOKFIELD;
    private const string LEAGUE = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS;
    private const string SECOND_LEAGUE = '/en/manage-league/' . LeagueFixture::LEAGUE_RIVERBEND;
    private const string LEAGUE_NAME = 'Brookfield Frost Pairs League';
    private const string EDITOR = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string HELPER = PlayerFixture::PLAYER_REGULAR;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheLeaguesEditorGetsThereFromEveryPageOfTheEvent(): void
    {
        TestingLogin::asPlayer($this->browser, self::EDITOR);
        $page = $this->open(self::EVENT);

        self::assertSame([[self::LEAGUE_NAME, self::LEAGUE], ['The table now', self::LEAGUE . '#table-now']], self::rows($page));
        self::assertSame([['League table', self::LEAGUE . '#table-now']], self::headLink($page));

        $page = $this->open(self::RESULTS);
        self::assertSame([['League table', self::LEAGUE . '#table-now']], self::headLink($page));
        // The Results tab's head is the event's name alone on a phone - this one fact stays
        self::assertCount(1, $page->filter('.mng--compact .mng-facts--stay > .mng-fact-stays [data-event-league-table]'));

        // A round's results desk stays as it is
        $roundId = $this->database->fetchOne('SELECT id FROM competition_round WHERE competition_id = :id LIMIT 1', ['id' => LeagueFixture::VENUE_A]);
        self::assertIsString($roundId);
        self::assertSame([], self::headLink($this->open('/en/manage-round-results/' . $roundId)));
    }

    public function testOnlyWhoeverMayOpenTheLeagueIsToldOfIt(): void
    {
        $this->database->insert('competition_maintainer', ['competition_id' => LeagueFixture::VENUE_A, 'player_id' => self::HELPER]);
        // A league nobody outside its team knows of
        $this->database->executeStatement('UPDATE league SET published_at = NULL WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        TestingLogin::asPlayer($this->browser, self::HELPER);

        foreach ([self::EVENT, self::RESULTS] as $address) {
            $page = $this->open($address);
            self::assertSame([], self::headLink($page), $address);
            self::assertSame([], self::rows($page), $address);
            self::assertStringNotContainsString(self::LEAGUE_NAME, (string) $this->browser->getResponse()->getContent(), $address);
        }

        // Its manager, who does not edit its home, opens its page - so the ways are theirs too
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddLeagueManager(LeagueFixture::LEAGUE_PAIRS, self::HELPER, self::EDITOR));
        self::getContainer()->get('services_resetter')->reset();
        $page = $this->open(self::EVENT);
        self::assertSame([[self::LEAGUE_NAME, self::LEAGUE], ['The table now', self::LEAGUE . '#table-now']], self::rows($page));
        self::assertCount(1, self::headLink($page));
        self::assertCount(1, $this->open(self::LEAGUE)->filter('section#table-now'));
    }

    public function testTheLeaguesAreAskedForOnceAPageAndNeverForAnOnlineEvent(): void
    {
        TestingLogin::asPlayer($this->browser, self::EDITOR);

        // The Overview has them in its head and in its rows
        foreach ([self::EVENT, self::RESULTS, self::EVENT . '/more'] as $address) {
            self::assertSame(1, $this->timesLeaguesAreAskedFor($address), $address);
        }

        $this->makeOnline();

        foreach ([self::EVENT, self::RESULTS, self::EVENT . '/more'] as $address) {
            self::assertSame(0, $this->timesLeaguesAreAskedFor($address), $address);
        }
    }

    public function testAnEventInTwoLeaguesNamesBoth(): void
    {
        $this->putARoundIntoTheSecondLeague();
        TestingLogin::asPlayer($this->browser, self::EDITOR);
        $page = $this->open(self::EVENT);

        self::assertSame([
            [self::LEAGUE_NAME, self::LEAGUE],
            ['The table now', self::LEAGUE . '#table-now'],
            ['Riverbend Solo League', self::SECOND_LEAGUE],
            ['The table now', self::SECOND_LEAGUE . '#table-now'],
        ], self::rows($page));
        // Which table is said beside each
        self::assertStringContainsString(self::LEAGUE_NAME, $page->filter('[data-event-leagues] li')->eq(1)->text());
        self::assertSame([['League tables', self::EVENT . '#event-leagues']], self::headLink($page));
        self::assertCount(1, $page->filter('section#event-leagues'));
    }

    public function testTheHeadOfTheLeagueLeadsToItsTable(): void
    {
        TestingLogin::asPlayer($this->browser, self::EDITOR);

        foreach ([self::LEAGUE, self::LEAGUE . '/weeks', self::LEAGUE . '/teams'] as $address) {
            $link = $this->open($address)->filter('.mng-facts [data-league-table-link]');
            self::assertSame(['The table now', self::LEAGUE . '#table-now'], [trim($link->text()), $link->attr('href')], $address);
        }

        // No week yet, so no table either
        self::assertCount(0, $this->open(self::SECOND_LEAGUE)->filter('[data-league-table-link], #table-now'));
    }

    public function testASeriesLeadsToItsOneLeagueAndCountsSeveral(): void
    {
        TestingLogin::asPlayer($this->browser, self::EDITOR);
        $page = $this->open(self::SERIES);
        self::assertSame([[self::LEAGUE_NAME, self::LEAGUE], ['The table now', self::LEAGUE . '#table-now']], self::rows($page));
        self::assertStringContainsString('Points and a table across several dates', $page->filter('li:has([data-series-leagues-link])')->text());
        // In its head on every tab
        foreach ([self::SERIES, '/en/edit-series/' . LeagueFixture::SERIES_BROOKFIELD] as $address) {
            self::assertSame([['League table', self::LEAGUE . '#table-now']], self::headLink($this->open($address)), $address);
        }

        // A ranking over time has a page of another kind, and no table of weeks
        $this->database->executeStatement("UPDATE league SET kind = 'rolling' WHERE id = :id", ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $page = $this->open(self::SERIES);
        self::assertSame([], [...self::rows($page), ...self::headLink($page)]);
        $this->database->executeStatement("UPDATE league SET kind = 'season' WHERE id = :id", ['id' => LeagueFixture::LEAGUE_PAIRS]);

        $this->database->executeStatement('UPDATE league SET series_id = :series, organization_id = NULL WHERE id = :id', ['series' => LeagueFixture::SERIES_BROOKFIELD, 'id' => LeagueFixture::LEAGUE_RIVERBEND]);
        $page = $this->open(self::SERIES);
        self::assertSame([], [...self::rows($page), ...self::headLink($page)]);
        self::assertStringContainsString('2 leagues', $page->filter('li:has([data-series-leagues-link])')->text());

        // An online series stays as it is until March 2027
        $this->database->executeStatement('DELETE FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]);
        $this->database->executeStatement('UPDATE competition_series SET is_online = true WHERE id = :id', ['id' => LeagueFixture::SERIES_BROOKFIELD]);
        $page = $this->open(self::SERIES);
        self::assertSame([], [...self::rows($page), ...self::headLink($page)]);
    }

    public function testAnOnlineEventShowsNothingNew(): void
    {
        $this->makeOnline();
        TestingLogin::asPlayer($this->browser, self::EDITOR);

        foreach ([self::EVENT, self::RESULTS, self::EVENT . '/more', '/en/participants-sheet/' . LeagueFixture::VENUE_A] as $address) {
            $page = $this->open($address);
            self::assertSame([], self::headLink($page), $address);
            self::assertSame([], self::rows($page), $address);
            self::assertCount(0, $page->filter('[data-claim-slips-link], [data-sheet-tool="claim-slips"]'), $address);
        }
    }

    public function testClaimSlipsAreOfferedWhileSomebodyHasNoProfile(): void
    {
        $notLinked = $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = :id AND deleted_at IS NULL AND player_id IS NULL', ['id' => LeagueFixture::VENUE_A]);
        self::assertIsInt($notLinked);
        self::assertGreaterThan(1, $notLinked);
        TestingLogin::asPlayer($this->browser, self::EDITOR);

        $row = $this->open(self::EVENT . '/more')->filter('li:has([data-claim-slips-link])');
        self::assertStringContainsString($notLinked . ' people not linked yet', $row->text());
        $address = $row->filter('a')->attr('href');
        self::assertIsString($address);
        self::assertStringStartsWith('/en/name-tags/' . LeagueFixture::VENUE_A . '?', $address);
        self::assertStringContainsString('kind=claims', $address);
        self::assertSame('Print claim slips', trim($this->open('/en/participants-sheet/' . LeagueFixture::VENUE_A)->filter('[data-sheet-tool="claim-slips"]')->text()));

        // Online timing hands out personal links instead
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->getRepository(CompetitionRound::class)->findOneBy(['competition' => LeagueFixture::VENUE_A]);
        self::assertInstanceOf(CompetitionRound::class, $round);
        $online = new OnlineRound(Uuid::uuid7(), $round, TestClock::now(), null);
        $entityManager->persist($online);
        $entityManager->flush();
        $this->assertNoClaimSlips();

        // Everybody has a profile (here: nobody without one is on the list any more)
        $this->database->executeStatement('DELETE FROM online_round WHERE id = :id', ['id' => $online->id->toString()]);
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE competition_id = :id AND player_id IS NULL', ['id' => LeagueFixture::VENUE_A]);
        $this->assertNoClaimSlips();
    }

    /** A date of a series is online when its series is (EventIsOnline) - its own flag is a copy */
    private function makeOnline(): void
    {
        $this->database->executeStatement('UPDATE competition SET is_online = true WHERE id = :id', ['id' => LeagueFixture::VENUE_A]);
        $this->database->executeStatement('UPDATE competition_series SET is_online = true WHERE id = :id', ['id' => LeagueFixture::SERIES_BROOKFIELD]);
    }

    /** How often the page runs GetLeaguesOfEvent */
    private function timesLeaguesAreAskedFor(string $address): int
    {
        $this->startCountingQueries($this->browser);
        $this->open($address);

        return count(array_filter($this->executedSql($this->browser), static fn (string $sql): bool => preg_match('/FROM league l\s+WHERE l\.id IN \(\s*SELECT lw\.league_id/', $sql) === 1));
    }

    private function assertNoClaimSlips(): void
    {
        self::assertCount(0, $this->open(self::EVENT . '/more')->filter('[data-claim-slips-link]'));
        self::assertCount(0, $this->open('/en/participants-sheet/' . LeagueFixture::VENUE_A)->filter('[data-sheet-tool="claim-slips"]'));
    }

    private function putARoundIntoTheSecondLeague(): void
    {
        $weekId = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO league_week (id, league_id, position) VALUES (:id, :league, 1)',
            ['id' => $weekId, 'league' => LeagueFixture::LEAGUE_RIVERBEND],
        );
        $this->database->executeStatement(
            'INSERT INTO league_week_round (id, week_id, round_id, make_up) SELECT gen_uuid_v7(), :week, r.id, true FROM competition_round r WHERE r.competition_id = :event ORDER BY r.id LIMIT 1',
            ['week' => $weekId, 'event' => LeagueFixture::VENUE_A],
        );
    }

    private function open(string $address): Crawler
    {
        $page = $this->browser->request('GET', $address);
        self::assertResponseIsSuccessful($address);

        return $page;
    }

    /**
     * @return list<array{string, null|string}>
     */
    private static function rows(Crawler $page): array
    {
        return $page->filter('[data-event-leagues] a')->each(static fn (Crawler $link): array => [trim($link->text()), $link->attr('href')]);
    }

    /**
     * @return list<array{string, null|string}>
     */
    private static function headLink(Crawler $page): array
    {
        return $page->filter('.mng-head [data-event-league-table]')->each(static fn (Crawler $link): array => [trim($link->text()), $link->attr('href')]);
    }
}
