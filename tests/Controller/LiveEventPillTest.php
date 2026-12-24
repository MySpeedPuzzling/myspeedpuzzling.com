<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Query\GetLiveEventCandidates;
use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\ThrowingCache;
use Symfony\Component\Messenger\MessageBusInterface;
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
        // When: its round at 16:00 UTC (18:00 in Prague), 60 minutes - in 4 h, a still dot, the exact time for who asks
        $when = $link->filter('.live-event-pill-when');
        self::assertSame('in 4 h', trim($when->text()));
        self::assertSame('starts at 18:00', $when->attr('title'));
        self::assertStringContainsString('is-upcoming', (string) $link->filter('.live-dot')->attr('class'));
        self::assertSame('Lakeside Puzzle Day is on today – in 4 h (starts at 18:00)', $link->attr('aria-label'));
        $start = new \DateTimeImmutable(self::TODAY . ' 16:00:00 UTC')->getTimestamp();
        self::assertSame('[[' . $start . ',' . ($start + 3600) . ']]', $link->attr('data-windows'));
        // One thing to tap: no × any more
        self::assertCount(1, $pill->filter('a, button'));
        self::assertStringContainsString('"in_hours":"in %hours% h"', (string) $pill->attr('data-live-event-pill-texts-value'));
        // One time format: the browser picks one of the server's texts for each start, never formats a time itself
        self::assertSame([[$start, 'Europe/Prague', 'starts at 18:00', 'starts at 18:00 (Czechia Time)']], json_decode((string) $link->attr('data-starts'), true));
        self::assertSame((string) new \DateTimeImmutable(self::TODAY . ' 22:00:00 UTC')->getTimestamp(), $link->attr('data-gone-at'), 'midnight in Prague');
        self::assertSame('', $pill->attr('data-live-event-pill-viewer-zone-value'));

        // A player whose saved zone reads another hour is told whose 18:00 it is
        $this->connection($browser)->executeStatement("UPDATE player SET timezone = 'America/New_York' WHERE id = :id", ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $zoned = $this->pill($browser, self::PAGE);
        self::assertSame('starts at 18:00 (Czechia Time)', $zoned->filter('.live-event-pill-when')->attr('title'));
        self::assertSame('America/New_York', $zoned->attr('data-live-event-pill-viewer-zone-value'));
        $this->connection($browser)->executeStatement('UPDATE player SET timezone = NULL WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);

        // Not on the page it leads to, nor on the event's other pages
        $this->assertNoPill($browser, '/en/events/lakeside-puzzle-day');

        // Not on a page whose main content is a form at the bottom (the comparison launcher's opt-out)
        $this->assertNoPill($browser, '/en/puzzle-add');

        // In the app: on a normal page yes, never on a page the app opens as a sheet (a modal route)
        $ios = ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.3.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button auth-state top-bar nav-badges overlay]'];
        $browser->request('GET', self::PAGE, server: $ios);
        self::assertSelectorExists('body > .live-event-pill.is-ios-app');
        $terms = $browser->getContainer()->get('router')->generate('terms_of_service');
        $browser->request('GET', $terms, server: $ios);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.live-event-pill', 'no pill on the sheet ' . $terms);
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
        // The soonest start of the two: 19:00 in Auckland is 18 h away
        self::assertSame('2 events · next in 18 h', trim($pill->filter('.live-event-pill-link .live-event-pill-name')->text()));
        self::assertStringContainsString('is-upcoming', (string) $pill->filter('.live-event-pill-link .live-dot')->attr('class'));
        $rows = $pill->filter('.live-event-pill-row');
        self::assertSame(['/en/events/puzzle-fair-week', '/en/events/waitemata-puzzle-night'], $rows->each(static fn (Crawler $row): string => (string) $row->attr('href')));
        // Each row its own time: the fair has no start time - just "Today", a grey dot
        self::assertSame(['Today', 'in 18 h'], $rows->each(static fn (Crawler $row): string => trim($row->filter('.live-event-pill-row-when')->text())));
        self::assertStringContainsString('is-today', (string) $rows->first()->filter('.live-dot')->attr('class'));
        self::assertSame('2 events today', $pill->filter('.live-event-pill-menu')->attr('data-list-title'));
    }

    /**
     * "I'm going" alone counts: a participant row in no round at all, on a day the event happens - its round of today,
     * running now (11:30 UTC, 60 minutes): Live with the pulsing dot
     */
    public function testGoingInNoRoundStillCountsAndARunningRoundIsLive(): void
    {
        $browser = self::createClient();
        $connection = $this->connection($browser);
        $event = $this->event($browser, 'Going Only Gathering', 'going-only-gathering', roundAt: self::TODAY . ' 11:30:00', zone: 'Europe/Prague');
        $this->participant($browser, $event, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertFalse($connection->fetchOne(
            'SELECT 1 FROM competition_participant_round cpr JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cp.competition_id = :id',
            ['id' => $event],
        ), 'in no round');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $link = $this->pill($browser, self::PAGE)->filter('a.live-event-pill-link');
        self::assertSame('/en/events/going-only-gathering', $link->attr('href'));
        self::assertSame('Live', trim($link->filter('.live-event-pill-when')->text()));
        self::assertSame('', $link->filter('.live-event-pill-when')->attr('title'));
        self::assertStringContainsString('is-live', (string) $link->filter('.live-dot')->attr('class'));

        // The stopwatch decides once it counts down: started late at 12:10, the round has not begun - "in 10 min". Even
        // when it was planned for yesterday: the stopwatch's day is an event day too
        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = :planned, stopwatch_status = 'scheduled', stopwatch_started_at = :at WHERE competition_id = :id",
            ['planned' => '2026-10-13 11:30:00', 'at' => self::TODAY . ' 12:10:00', 'id' => $event],
        );
        $this->forget($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame('in 10 min', trim($this->pill($browser, self::PAGE)->filter('.live-event-pill-when')->text()));

        // A round without a start time (start_time_known = false): no time, just "Today"
        $connection->executeStatement("UPDATE competition_round SET starts_at = :today, start_time_known = false, stopwatch_status = NULL WHERE competition_id = :id", ['today' => self::TODAY . ' 11:30:00', 'id' => $event]);
        $this->forget($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $link = $this->pill($browser, self::PAGE)->filter('a.live-event-pill-link');
        self::assertSame('Today', trim($link->filter('.live-event-pill-when')->text()));
        self::assertStringContainsString('is-today', (string) $link->filter('.live-dot')->attr('class'));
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

        // Per player: the next player on the same worker (the cache kept) never gets the first one's answer or token
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(OnlineRoundsFixture::TOKEN_CONNECTED, (string) $browser->getResponse()->getContent());
        self::assertSelectorNotExists('.live-event-pill');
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

    /**
     * One render, every row that does not count: a participant row that is gone or waiting, and a participant (not an
     * organiser) of an event nobody else may see yet or any more
     */
    public function testOnlyAGoingParticipantOfAPublicEventCounts(): void
    {
        $browser = self::createClient();
        $connection = $this->connection($browser);
        $player = PlayerFixture::PLAYER_WITH_FAVORITES;
        $round = self::TODAY . ' 17:00:00';

        $shown = $this->event($browser, 'Visible Puzzle Evening', 'visible-puzzle-evening', roundAt: $round, zone: 'Europe/Prague');
        $this->participant($browser, $shown, $player);

        $hidden = [];
        foreach (['Left Night', 'Waitlist Night', 'Unapproved Night', 'Rejected Night', 'Draft Night', 'Rejected Series Night', 'Draft Series Night'] as $name) {
            $hidden[$name] = $this->event($browser, $name, strtolower(str_replace(' ', '-', $name)) . '-live', roundAt: $round, zone: 'Europe/Prague');
            $this->participant($browser, $hidden[$name], $player);
        }

        $connection->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE competition_id = :id', ['id' => $hidden['Left Night']]);
        $connection->executeStatement("UPDATE competition SET registration_managed = true WHERE id = :id", ['id' => $hidden['Waitlist Night']]);
        $connection->executeStatement("UPDATE competition_participant SET registration_status = 'waitlisted' WHERE competition_id = :id", ['id' => $hidden['Waitlist Night']]);
        $connection->executeStatement('UPDATE competition SET approved_at = NULL WHERE id = :id', ['id' => $hidden['Unapproved Night']]);
        $connection->executeStatement('UPDATE competition SET rejected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $hidden['Rejected Night']]);
        $connection->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => $hidden['Draft Night']]);
        foreach (['Rejected Series Night' => 'rejected_at = ' . TestClock::SQL_NOW, 'Draft Series Night' => 'is_draft = true'] as $name => $state) {
            $series = Uuid::uuid7()->toString();
            $connection->executeStatement(
                "INSERT INTO competition_series (id, name, slug, approved_at, created_at) VALUES (:id, :name, :slug, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
                ['id' => $series, 'name' => $name . ' Series', 'slug' => strtolower(str_replace(' ', '-', $name)) . '-series'],
            );
            $connection->executeStatement("UPDATE competition_series SET {$state} WHERE id = :id", ['id' => $series]);
            $connection->executeStatement('UPDATE competition SET series_id = :series WHERE id = :id', ['series' => $series, 'id' => $hidden[$name]]);
        }

        TestingLogin::asPlayer($browser, $player);
        $pill = $this->pill($browser, self::PAGE);
        self::assertSame('/en/events/visible-puzzle-evening', $pill->filter('a.live-event-pill-link')->attr('href'));
        // One event only: the link, no list
        self::assertCount(0, $pill->filter('.live-event-pill-row'));
        foreach (array_keys($hidden) as $name) {
            self::assertStringNotContainsString($name, $pill->outerHtml(), $name);
        }
    }

    public function testAPairsOtherMemberGetsItToo(): void
    {
        $browser = self::createClient();
        $connection = $this->connection($browser);
        $event = $this->event($browser, 'Pairs Under The Lanterns', 'pairs-under-the-lanterns', roundAt: null, zone: null, dateFrom: self::TODAY);
        $round = $this->round($browser, $event, self::TODAY . ' 18:00:00', 'Europe/Prague');
        $captain = $this->participant($browser, $event, PlayerFixture::PLAYER_REGULAR);
        $member = $this->participant($browser, $event, PlayerFixture::PLAYER_WITH_FAVORITES);
        $team = Uuid::uuid7()->toString();
        $connection->insert('competition_team', ['id' => $team, 'round_id' => $round, 'name' => 'Lantern Pair']);
        $captainEntry = Uuid::uuid7()->toString();
        $connection->insert('competition_participant_round', ['id' => $captainEntry, 'participant_id' => $captain, 'round_id' => $round, 'team_id' => $team]);
        $connection->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $member, 'round_id' => $round, 'team_id' => $team]);
        $connection->executeStatement('UPDATE competition_team SET online_captain_round_id = :entry WHERE id = :id', ['entry' => $captainEntry, 'id' => $team]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame('/en/events/pairs-under-the-lanterns', $this->pill($browser, self::PAGE)->filter('a.live-event-pill-link')->attr('href'));
    }

    /**
     * Joining and leaving go through the bus: the player's cached answer is forgotten after the commit
     * (ForgetLiveEventShortcutsMiddleware), so the very next page tells the truth - no waiting for the 3 minutes
     */
    public function testJoiningShowsItOnTheNextPageAndLeavingHidesIt(): void
    {
        $browser = self::createClient();
        $event = $this->event($browser, 'Join Today Jam', 'join-today-jam', roundAt: self::TODAY . ' 19:00:00', zone: 'Europe/Prague');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        // The empty answer is cached now
        $this->assertNoPill($browser, self::PAGE);

        /** @var MessageBusInterface $bus */
        $bus = $browser->getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new JoinCompetition($event, PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertSame('/en/events/join-today-jam', $this->pill($browser, self::PAGE)->filter('a.live-event-pill-link')->attr('href'));

        $bus->dispatch(new LeaveCompetition($event, PlayerFixture::PLAYER_WITH_FAVORITES));
        $this->assertNoPill($browser, self::PAGE);
    }

    /**
     * 12:00 UTC is already 02:00 tomorrow on Kiritimati (UTC+14) and still 01:00 today in Pago Pago (UTC-11): rounds
     * at 23:30 their time, read through the statement's window, are on "today" only where that day is today there
     */
    public function testARoundLateInTheDayAtTheEdgesOfTheWorld(): void
    {
        $browser = self::createClient();
        $player = PlayerFixture::PLAYER_WITH_FAVORITES;
        // 23:30 on 15 Oct in Kiritimati = 09:30 UTC on 15 Oct: today there
        $this->participant($browser, $this->event($browser, 'Line Islands Tonight', 'line-islands-tonight', roundAt: '2026-10-15 09:30:00', zone: 'Pacific/Kiritimati', country: 'ki'), $player);
        // 23:30 on 14 Oct in Kiritimati = 09:30 UTC on 14 Oct: yesterday there
        $this->participant($browser, $this->event($browser, 'Line Islands Last Night', 'line-islands-last-night', roundAt: '2026-10-14 09:30:00', zone: 'Pacific/Kiritimati', country: 'ki'), $player);
        // 23:30 on 14 Oct in Pago Pago = 10:30 UTC on 15 Oct: today there
        $this->participant($browser, $this->event($browser, 'Samoa Tonight', 'samoa-tonight', roundAt: '2026-10-15 10:30:00', zone: 'Pacific/Pago_Pago', country: 'as'), $player);
        // 23:30 on 13 Oct in Pago Pago = 10:30 UTC on 14 Oct: yesterday there
        $this->participant($browser, $this->event($browser, 'Samoa Last Night', 'samoa-last-night', roundAt: '2026-10-14 10:30:00', zone: 'Pacific/Pago_Pago', country: 'as'), $player);

        TestingLogin::asPlayer($browser, $player);
        $pill = $this->pill($browser, self::PAGE);
        self::assertSame(
            ['/en/events/line-islands-tonight', '/en/events/samoa-tonight'],
            $pill->filter('.live-event-pill-row')->each(static fn (Crawler $row): string => (string) $row->attr('href')),
        );
        // Their 23:30 is 21 h 30 min and 22 h 30 min away - rounded to whole hours from 3 h on
        self::assertSame(
            ['in 22 h', 'in 23 h'],
            $pill->filter('.live-event-pill-row-when')->each(static fn (Crawler $when): string => trim($when->text())),
        );
    }

    /**
     * The pill is a convenience: a cache that cannot be reached (or a row that cannot be read inside it) shows no pill,
     * logs a warning and never breaks the page
     */
    public function testABrokenCacheNeverBreaksThePage(): void
    {
        $browser = self::createClient();
        $container = $browser->getContainer();
        /** @var GetLiveEventCandidates $query */
        $query = $container->get(GetLiveEventCandidates::class);
        /** @var ClockInterface $clock */
        $clock = $container->get(ClockInterface::class);
        $logger = new InMemoryLogger();
        $container->set(LiveEventShortcuts::class, new LiveEventShortcuts($query, $clock, new ThrowingCache(), $logger));

        $event = $this->event($browser, 'Cache Down Day', 'cache-down-day', roundAt: self::TODAY . ' 16:00:00', zone: 'Europe/Prague');
        $this->participant($browser, $event, PlayerFixture::PLAYER_WITH_FAVORITES);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $this->assertNoPill($browser, self::PAGE);
        self::assertTrue($logger->hasRecord('warning', 'could not read the player\'s events'));
        $ours = array_values(array_filter($logger->records, static fn (array $record): bool => str_contains($record['message'], 'could not read')));
        self::assertInstanceOf(\RuntimeException::class, $ours[0]['context']['exception'] ?? null, 'the whole exception is logged');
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

    private function round(KernelBrowser $browser, string $competitionId, string $startsAt, string $zone): string
    {
        $id = Uuid::uuid7()->toString();
        $this->connection($browser)->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, timezone, slug) VALUES (:id, :competition, 'Round', 60, :startsAt, :zone, :slug)",
            ['id' => $id, 'competition' => $competitionId, 'startsAt' => $startsAt, 'zone' => $zone, 'slug' => 'round-' . substr($id, -6)],
        );

        return $id;
    }

    private function participant(KernelBrowser $browser, string $competitionId, string $playerId): string
    {
        $id = Uuid::uuid7()->toString();
        $this->connection($browser)->executeStatement(
            "INSERT INTO competition_participant (id, name, competition_id, player_id, connected_at, source) VALUES (:id, 'Them', :competition, :player, " . TestClock::SQL_NOW . ", 'self_joined')",
            ['id' => $id, 'competition' => $competitionId, 'player' => $playerId],
        );

        return $id;
    }

    /**
     * An event edit reaches a player within the answer's 3 minutes (LiveEventShortcuts::CACHE_SECONDS) - a test changing
     * events by SQL between two requests does not wait
     */
    private function forget(KernelBrowser $browser, string $playerId): void
    {
        /** @var LiveEventShortcuts $shortcuts */
        $shortcuts = $browser->getContainer()->get(LiveEventShortcuts::class);
        $shortcuts->forget([$playerId]);
    }

    private function connection(KernelBrowser $browser): Connection
    {
        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);

        return $connection;
    }
}
