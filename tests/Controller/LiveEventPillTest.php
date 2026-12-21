<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Your event is live" (docs/features/live-event-shortcut.md): who sees the pill on which day, where it leads, where it
 * keeps away. The clock stands at TestClock::FROZEN_NOW (2026-10-14 12:00 UTC); a page of no event is the FAQ.
 */
final class LiveEventPillTest extends WebTestCase
{
    private const string PAGE = '/en/faq';
    private const string TODAY = '2026-10-14';

    public function testAParticipantSeesTheirEventOfTodayAndAGuestDoesNot(): void
    {
        $browser = self::createClient();
        $event = $this->event($browser, 'Lakeside Puzzle Day', 'lakeside-puzzle-day', roundAt: self::TODAY . ' 16:00:00', zone: 'Europe/Prague');
        $this->participant($browser, $event, PlayerFixture::PLAYER_WITH_FAVORITES);

        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.live-event-pill');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $pill = $this->pill($browser, self::PAGE);
        $link = $pill->filter('a.live-event-pill-link');
        self::assertSame('/en/events/lakeside-puzzle-day', $link->attr('href'));
        self::assertSame('Lakeside Puzzle Day', trim($link->filter('.live-event-pill-name')->text()));
        // The event page needs no word
        self::assertCount(0, $link->filter('.live-event-pill-role'));
        self::assertSame('Lakeside Puzzle Day is on today', $link->attr('aria-label'));
        self::assertSame('["' . $event . ':' . self::TODAY . '"]', $pill->attr('data-live-event-pill-keys-value'));
        self::assertSame('Hide until the next event day', $pill->filter('.live-event-pill-dismiss')->attr('aria-label'));

        // Not on the page it leads to, nor on the event's other pages
        $this->assertNoPill($browser, '/en/events/lakeside-puzzle-day');

        // Not on a page whose main content is a form at the bottom (the comparison launcher's opt-out)
        $this->assertNoPill($browser, '/en/puzzle-add');
    }

    public function testOnlyTheDaysItsRoundsStartInItsZone(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        // 12:00 UTC is 01:00 the next day in Auckland: a round there "today" in UTC is yesterday's
        $yesterdayThere = $this->event($browser, 'Harbour Bridge Jigsaw', 'harbour-bridge-jigsaw', roundAt: '2026-10-13 22:00:00', zone: 'Pacific/Auckland', country: 'nz');
        $this->participant($browser, $yesterdayThere, PlayerFixture::PLAYER_WITH_FAVORITES);
        // Tomorrow in UTC, today in Auckland (15 Oct 19:00 NZDT)
        $todayThere = $this->event($browser, 'Waitemata Puzzle Night', 'waitemata-puzzle-night', roundAt: '2026-10-15 06:00:00', zone: 'Pacific/Auckland', country: 'nz');
        $this->participant($browser, $todayThere, PlayerFixture::PLAYER_WITH_FAVORITES);
        // Rounds on the day before and the day after - none today
        $notToday = $this->event($browser, 'Two Evenings Cup', 'two-evenings-cup', roundAt: '2026-10-13 18:00:00', zone: 'Europe/Prague');
        $this->round($browser, $notToday, '2026-10-15 18:00:00', 'Europe/Prague');
        $this->participant($browser, $notToday, PlayerFixture::PLAYER_WITH_FAVORITES);
        // Without rounds: its declared days
        $declared = $this->event($browser, 'Puzzle Fair Week', 'puzzle-fair-week', roundAt: null, zone: null, dateFrom: '2026-10-12', dateTo: '2026-10-16');
        $this->participant($browser, $declared, PlayerFixture::PLAYER_WITH_FAVORITES);

        $pill = $this->pill($browser, self::PAGE);
        self::assertSame('2 events today', trim($pill->filter('.live-event-pill-link .live-event-pill-name')->text()));
        $rows = $pill->filter('.live-event-pill-row');
        self::assertSame(['/en/events/puzzle-fair-week', '/en/events/waitemata-puzzle-night'], $rows->each(static fn (Crawler $row): string => (string) $row->attr('href')));
        self::assertSame('["' . $declared . ':' . self::TODAY . '","' . $todayThere . ':2026-10-15"]', $pill->attr('data-live-event-pill-keys-value'));
    }

    public function testAnOrganiserIsLedToTheirStartingPointOfTheDay(): void
    {
        $browser = self::createClient();
        $connection = $this->connection($browser);
        $event = $this->event($browser, 'Mill Town Open', 'mill-town-open', roundAt: self::TODAY . ' 09:00:00', zone: 'Europe/Prague');
        $connection->insert('competition_maintainer', ['competition_id' => $event, 'player_id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        // Taking part too: organising wins
        $this->participant($browser, $event, PlayerFixture::PLAYER_WITH_FAVORITES);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $link = $this->pill($browser, self::PAGE)->filter('a.live-event-pill-link');
        self::assertSame('/en/manage-event/' . $event, $link->attr('href'));
        self::assertSame('Manage', trim($link->filter('.live-event-pill-role')->text()));

        $this->assertNoPill($browser, '/en/manage-event/' . $event);
        $this->assertNoPill($browser, '/en/events/mill-town-open');

        // A rejected event never counts, not even for its team
        $connection->executeStatement('UPDATE competition SET rejected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $event]);
        $this->forget($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->assertNoPill($browser, self::PAGE);
    }

    public function testTheSeriesAndOrganizationTeamsOrganiseItsEditionsAndAnAdminDoesNot(): void
    {
        $browser = self::createClient();
        $connection = $this->connection($browser);
        $organization = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO organization (id, name, slug, created_at, approved_at) VALUES (:id, 'Lantern Club', 'lantern-club-live', " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $organization],
        );
        $connection->insert('organization_maintainer', ['player_id' => PlayerFixture::PLAYER_PRIVATE, 'organization_id' => $organization]);
        $series = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_series (id, name, slug, organization_id, approved_at, created_at) VALUES (:id, 'Lantern Nights', 'lantern-nights-live', :organization, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $series, 'organization' => $organization],
        );
        $connection->insert('competition_series_maintainer', ['competition_series_id' => $series, 'player_id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $edition = $this->event($browser, 'Lantern Night 7', 'lantern-night-7', roundAt: self::TODAY . ' 18:00:00', zone: 'Europe/Prague');
        $connection->executeStatement('UPDATE competition SET series_id = :series WHERE id = :id', ['series' => $series, 'id' => $edition]);

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_PRIVATE] as $playerId) {
            TestingLogin::asPlayer($browser, $playerId);
            self::assertSame('/en/manage-event/' . $edition, $this->pill($browser, self::PAGE)->filter('a.live-event-pill-link')->attr('href'), $playerId);
        }

        // An admin may edit every event - and gets no pill for one they neither run nor take part in
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertStringNotContainsString('Lantern Night 7', $crawler->filter('body')->text());
    }

    public function testADraftCountsOnlyForItsTeamAndAPersonalLinkLeadsToTheCompetePage(): void
    {
        $browser = self::createClient();
        $connection = $this->connection($browser);
        // Online Test Cup (a draft PLAYER_ADMIN set up) runs today; PLAYER_REGULAR holds a confirmed personal link
        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = TIMESTAMP '" . self::TODAY . " 18:00:00', timezone = 'Europe/Prague' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        // Euro Jigsaw Jam (PLAYER_REGULAR runs it) is not today in this test
        $connection->executeStatement(
            "UPDATE competition SET date_from = date_from + INTERVAL '40 days', date_to = date_to + INTERVAL '40 days' WHERE id = :id",
            ['id' => CompetitionFixture::COMPETITION_RECURRING_ONLINE],
        );

        // Its creator: the online event's Online timing, a draft included
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $link = $this->pill($browser, self::PAGE)->filter('a.live-event-pill-link');
        self::assertSame('/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/links', $link->attr('href'));
        self::assertSame('Online timing', trim($link->filter('.live-event-pill-role')->text()));
        // None of its pages: Online timing, a round's control room
        $this->assertNoPill($browser, '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/links');
        $this->assertNoPill($browser, '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/control');

        // A participant who may not edit it: a draft is nobody else's
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->assertNoPill($browser, self::PAGE);

        // Published: their personal competition page
        $connection->executeStatement(
            'UPDATE competition SET is_draft = false, approved_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP],
        );
        $this->forget($browser, PlayerFixture::PLAYER_REGULAR);
        $link = $this->pill($browser, self::PAGE)->filter('a.live-event-pill-link');
        self::assertSame('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, $link->attr('href'));
        self::assertSame('Compete', trim($link->filter('.live-event-pill-role')->text()));
    }

    public function testBesideTheComparisonLauncherItLeavesItsRoom(): void
    {
        $browser = self::createClient();
        $event = $this->event($browser, 'Corner Piece Social', 'corner-piece-social', roundAt: self::TODAY . ' 19:00:00', zone: 'Europe/Prague');
        $this->participant($browser, $event, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->connection($browser)->insert('comparison_subject', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => PlayerFixture::PLAYER_WITH_FAVORITES,
            'subject_player_id' => PlayerFixture::PLAYER_REGULAR,
            'added_at' => TestClock::FROZEN_NOW,
        ]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $pill = $this->pill($browser, self::PAGE);
        self::assertStringContainsString('is-beside-comparison', (string) $pill->attr('class'));
        self::assertSelectorExists('body > .comparison-launcher');
        // One room under the page for both: the footer's padding, never a second spacer
        self::assertSelectorCount(0, 'body > .comparison-launcher-spacer');
    }

    private function pill(KernelBrowser $browser, string $url): Crawler
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $pill = $crawler->filter('body > .live-event-pill');
        self::assertCount(1, $pill, 'the pill on ' . $url);

        return $pill;
    }

    private function assertNoPill(KernelBrowser $browser, string $url): void
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.live-event-pill', 'no pill on ' . $url);
    }

    /**
     * An approved one-time event, with a round at $roundAt (UTC) in $zone - or without rounds, dated by its declared days
     */
    private function event(KernelBrowser $browser, string $name, string $slug, null|string $roundAt, null|string $zone, string $country = 'cz', null|string $dateFrom = null, null|string $dateTo = null): string
    {
        $id = Uuid::uuid7()->toString();
        $this->connection($browser)->executeStatement(
            "INSERT INTO competition (id, name, slug, location, location_country_code, date_from, date_to, is_online, approved_at, created_at)
             VALUES (:id, :name, :slug, 'Town hall', :country, :dateFrom, :dateTo, false, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $id, 'name' => $name, 'slug' => $slug, 'country' => $country, 'dateFrom' => $dateFrom ?? substr((string) $roundAt, 0, 10), 'dateTo' => $dateTo],
        );

        if ($roundAt !== null) {
            $this->round($browser, $id, $roundAt, (string) $zone);
        }

        return $id;
    }

    private function round(KernelBrowser $browser, string $competitionId, string $startsAt, string $zone): void
    {
        $id = Uuid::uuid7()->toString();
        $this->connection($browser)->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, timezone, slug) VALUES (:id, :competition, 'Round', 60, :startsAt, :zone, :slug)",
            ['id' => $id, 'competition' => $competitionId, 'startsAt' => $startsAt, 'zone' => $zone, 'slug' => 'round-' . substr($id, -6)],
        );
    }

    private function participant(KernelBrowser $browser, string $competitionId, string $playerId): void
    {
        $this->connection($browser)->executeStatement(
            "INSERT INTO competition_participant (id, name, competition_id, player_id, connected_at, source) VALUES (:id, 'Them', :competition, :player, " . TestClock::SQL_NOW . ", 'self_joined')",
            ['id' => Uuid::uuid7()->toString(), 'competition' => $competitionId, 'player' => $playerId],
        );
    }

    /**
     * An event edit reaches a player within the answer's 3 minutes (LiveEventShortcuts::CACHE_SECONDS) - a test changing
     * events by SQL between two requests does not wait
     */
    private function forget(KernelBrowser $browser, string $playerId): void
    {
        /** @var LiveEventShortcuts $shortcuts */
        $shortcuts = $browser->getContainer()->get(LiveEventShortcuts::class);
        $shortcuts->forget($playerId);
    }

    private function connection(KernelBrowser $browser): Connection
    {
        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);

        return $connection;
    }
}
