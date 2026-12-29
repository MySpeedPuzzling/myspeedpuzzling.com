<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The host's two cards at the top of an online event's Overview (OnlineEventHostCards): the control room of the round to
 * run now or next and the join link - which round, which state, and that the page has one solid button in each of them.
 */
final class OnlineHostCardsTest extends WebTestCase
{
    private const string EVENT = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string SECOND = '018d0050-0000-0000-0000-000000000a01';
    private const string TOKEN = 'TheJoinLinkOfThisTest2';

    public function testTheCardsFromAWeekBeforeToTheLastPublishedResult(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // A draft three weeks before, the link off: publishing or what is left comes first, the control room is an outline
        $crawler = $this->overview($browser);
        self::assertSame('Wed, 4 Nov, 19:00', $crawler->filter('[data-host-when]')->text());
        self::assertSame('off', $crawler->filter('#online-join-link')->attr('data-online-join-link'));
        self::assertSame('Turn on', $crawler->filter('#online-join-link form button')->text());
        self::assertSame('/en/manage-event/' . self::EVENT, $crawler->filter('#online-join-link input[name="return"]')->attr('value'));
        self::assertCount(0, $crawler->filter('#online-join-link svg, [data-host-also]'));
        self::assertStringNotContainsString('btn-primary', (string) $crawler->filter('[data-host-open]')->attr('class'));
        // Both cards say what these two lines said
        self::assertCount(0, $crawler->filter('[data-get-ready-row="start_timer"], [data-get-ready-row="join_link"]'));

        // Published, the link on, another round the same day
        $database = $this->database($browser);
        $database->executeStatement('UPDATE competition SET is_draft = false, online_join_token = :token WHERE id = :id', ['token' => self::TOKEN, 'id' => self::EVENT]);
        $database->executeStatement("INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, timezone) SELECT :id, competition_id, 'Second heat', 30, starts_at + INTERVAL '1 hour', 'second-heat', timezone FROM competition_round WHERE id = :round", ['id' => self::SECOND, 'round' => self::ROUND]);
        $database->executeStatement("INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule) SELECT :id, :second, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule FROM online_round WHERE round_id = :round", ['id' => '018d0050-0000-0000-0000-000000000a02', 'second' => self::SECOND, 'round' => self::ROUND]);
        $crawler = $this->overview($browser);
        self::assertSame(['Open the control room'], self::solid($crawler));
        self::assertSame('The same day: Second heat, 20:00', $crawler->filter('[data-host-also]')->text());
        self::assertStringContainsString('/control', (string) $crawler->filter('[data-host-also] a')->attr('href'));
        self::assertStringEndsWith('/join/' . self::TOKEN, $crawler->filter('[data-join-link-url]')->text());
        self::assertSame('0', $crawler->filter('[data-join-link-joined]')->attr('data-join-link-joined'));
        // The QR code is in the page, nothing is loaded for it
        self::assertCount(1, $crawler->filter('#online-join-link-qr > svg'));
        self::assertCount(2, $crawler->filter('#online-join-link [data-mng-confirm]'), 'New link and Turn off ask first');

        // Its day: "Today", and no second button for the control room in the rows of the rounds it leads to
        $this->move($database, "TIMESTAMP '2026-10-14 17:30:00'");
        $crawler = $this->overview($browser);
        self::assertSame('Today, 19:30', $crawler->filter('[data-host-when]')->text());
        self::assertSame('Also today: Second heat, 20:30', $crawler->filter('[data-host-also]')->text());
        self::assertSame(['Open the control room'], self::solid($crawler));
        self::assertCount(2, $crawler->filter('[data-event-now] [data-round]'));
        self::assertCount(0, $crawler->filter('[data-event-now] [data-round-main="live"]'));
        self::assertTrue(self::cardsFirst($crawler));

        // The first one's results wait, the second is still to come: the big time is the next one's, the cards stay on top
        $database->executeStatement("UPDATE competition_round SET starts_at = TIMESTAMP '2026-10-14 08:00:00' WHERE id = :round", ['round' => self::ROUND]);
        $database->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE round_id = :round', ['round' => self::ROUND]);
        $crawler = $this->overview($browser);
        self::assertSame('Today, 20:30', $crawler->filter('[data-host-when]')->text());
        self::assertSame(['Open the control room'], self::solid($crawler));
        self::assertTrue(self::cardsFirst($crawler));

        // Every result is in and waits, nothing is left to play: publishing is next and stands first, the cards below it
        $database->executeStatement('DELETE FROM competition_round WHERE id = :id', ['id' => self::SECOND]);
        $crawler = $this->overview($browser);
        self::assertFalse(self::cardsFirst($crawler));
        self::assertSame(['Check and publish: Online Round'], self::solid($crawler));
        self::assertStringContainsString('btn-outline-primary', (string) $crawler->filter('[data-host-open]')->attr('class'));
    }

    public function testARoundOfAnEarlierDayThatWaitsKeepsItsOwnButton(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $database = $this->database($browser);
        $second = ['id' => self::SECOND, 'round' => self::ROUND];
        $database->executeStatement('UPDATE competition SET is_draft = false, date_from = NULL, date_to = NULL WHERE id = :id', ['id' => self::EVENT]);
        $database->executeStatement("INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, timezone) SELECT :id, competition_id, 'Next week', 30, TIMESTAMP '2026-10-21 17:30:00', 'next-week', timezone FROM competition_round WHERE id = :round", $second);
        $database->executeStatement("INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule) SELECT gen_random_uuid(), :id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule FROM online_round WHERE round_id = :round", $second);
        $this->move($database, "TIMESTAMP '2026-10-12 17:30:00'");

        $crawler = $this->overview($browser);

        // The card leads to the next one; the one that waits is the thing to do now
        self::assertSame(self::SECOND, $crawler->filter('[data-host-control-room]')->attr('data-host-control-room'));
        self::assertSame(['Control room: Online Round'], self::solid($crawler));
        self::assertFalse(self::cardsFirst($crawler));

        // Nothing is left to come: the card leads to the one that waits, not to the last one played
        $database->executeStatement("UPDATE competition_round SET starts_at = TIMESTAMP '2026-10-12 18:30:00' WHERE id = :id", ['id' => self::SECOND]);
        $crawler = $this->overview($browser);
        self::assertSame(self::ROUND, $crawler->filter('[data-host-control-room]')->attr('data-host-control-room'));
        self::assertSame(['Open the control room'], self::solid($crawler));
        self::assertTrue(self::cardsFirst($crawler));
    }

    /**
     * The middle of an evening: the round that runs comes first, then the one whose start is set, whatever is still open in an earlier one
     */
    public function testTheRoundWhoseClockIsOnComesFirst(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $database = $this->database($browser);
        $second = ['id' => self::SECOND, 'round' => self::ROUND];
        $database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::EVENT]);
        $database->executeStatement("INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, timezone) SELECT :id, competition_id, 'Second heat', 60, starts_at, 'second-heat', timezone FROM competition_round WHERE id = :round", $second);
        $database->executeStatement("INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule) SELECT gen_random_uuid(), :id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule FROM online_round WHERE round_id = :round", $second);
        $this->move($database, "TIMESTAMP '2026-10-14 08:00:00'");
        // The first round is played but for one result, the second has not started
        $database->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE id IN (SELECT id FROM competition_participant_round WHERE round_id = :round LIMIT 1)', ['round' => self::ROUND]);
        $this->clock($database, self::ROUND, 'stopped', 120);
        self::assertSame(self::ROUND, $this->controlRoomOf($this->overview($browser)));

        // The second counts down: the host looks for its control room, the missing result is in Results
        $this->clock($database, self::SECOND, 'scheduled', -5);
        $crawler = $this->overview($browser);
        self::assertSame(self::SECOND, $this->controlRoomOf($crawler));
        self::assertSame(['Open the control room'], self::solid($crawler));

        // Two starts set ahead: the one that comes first, whatever their order in the schedule
        $this->clock($database, self::ROUND, 'scheduled', -90);
        self::assertSame(self::SECOND, $this->controlRoomOf($this->overview($browser)));
        $this->clock($database, self::SECOND, 'scheduled', -120);
        self::assertSame(self::ROUND, $this->controlRoomOf($this->overview($browser)));

        // One that runs comes before one whose start is set
        $this->clock($database, self::SECOND, 'running', 10);
        self::assertSame(self::SECOND, $this->controlRoomOf($this->overview($browser)));

        // A start in the past and no clock running, or one set for another day: today's order again
        $this->clock($database, self::ROUND, 'stopped', 120);
        $this->clock($database, self::SECOND, 'stopped', 90);
        self::assertSame(self::ROUND, $this->controlRoomOf($this->overview($browser)));
        $database->executeStatement('UPDATE competition_round SET stopwatch_status = NULL WHERE id = :id', ['id' => self::SECOND]);
        self::assertSame(self::ROUND, $this->controlRoomOf($this->overview($browser)));
        $database->executeStatement("UPDATE competition_round SET starts_at = TIMESTAMP '2026-10-20 08:00:00' WHERE id = :id", ['id' => self::SECOND]);
        $this->clock($database, self::SECOND, 'scheduled', -6 * 24 * 60);
        self::assertSame(self::ROUND, $this->controlRoomOf($this->overview($browser)));
        $database->executeStatement("UPDATE competition_round SET starts_at = TIMESTAMP '2026-10-14 08:00:00' WHERE id = :id", ['id' => self::SECOND]);

        // The second runs: the card, More and the ⋯ menu lead there, with the page's one solid button
        $this->clock($database, self::SECOND, 'running', 10);
        $crawler = $this->overview($browser);
        self::assertSame(self::SECOND, $this->controlRoomOf($crawler));
        self::assertSame(['Open the control room'], self::solid($crawler));
        self::assertTrue(self::cardsFirst($crawler));
        self::assertStringContainsString('Online Round', $crawler->filter('[data-host-also]')->text());

        // Both run: the one started last, whatever their order in the schedule
        $this->clock($database, self::ROUND, 'running', 5);
        self::assertSame(self::ROUND, $this->controlRoomOf($this->overview($browser)));
        $this->clock($database, self::ROUND, 'running', 15);
        self::assertSame(self::SECOND, $this->controlRoomOf($this->overview($browser)));

        // A clock nobody stopped ends with its limit, and with the extra time after it
        $this->clock($database, self::ROUND, 'stopped', 120);
        $this->clock($database, self::SECOND, 'running', 65);
        self::assertSame(self::ROUND, $this->controlRoomOf($this->overview($browser)));
        $database->executeStatement('UPDATE online_round SET extra_minutes = 10 WHERE round_id = :id', ['id' => self::SECOND]);
        self::assertSame(self::SECOND, $this->controlRoomOf($this->overview($browser)));
    }

    public function testNoCardsWithoutOnlineTimingNorForAnEventInPerson(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/manage-event/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-online-host]');

        // Online, but nobody can turn a join link on there and there is no control room
        $this->database($browser)->executeStatement('DELETE FROM online_round WHERE round_id = :round', ['round' => self::ROUND]);
        $this->overview($browser);
        self::assertSelectorNotExists('[data-online-host]');
    }

    private function overview(KernelBrowser $browser): Crawler
    {
        $crawler = $browser->request('GET', '/en/manage-event/' . self::EVENT);
        self::assertResponseIsSuccessful();
        $this->assertTheSameRoundEverywhere($browser, $crawler);

        return $crawler;
    }

    /**
     * "Control room" on More and in the event's ⋯ menu leads where the Overview's card does (OnlineRoundToRun)
     */
    private function assertTheSameRoundEverywhere(KernelBrowser $browser, Crawler $overview): void
    {
        $path = static fn (Crawler $link): null|string => $link->count() === 0 ? null : (string) parse_url((string) $link->attr('href'), PHP_URL_PATH);
        $card = $path($overview->filter('[data-host-open]'));

        $more = $browser->request('GET', '/en/manage-event/' . self::EVENT . '/more');
        self::assertResponseIsSuccessful();
        self::assertSame($card, $path($more->filter('[data-online-control-link]')), 'More');

        if ($card !== null) {
            self::assertStringContainsString(' · ' . $overview->filter('[data-host-when]')->text(), $more->filter('.mng-setting:has([data-online-control-link]) .mng-setting-value')->text());
        }

        $menu = $browser->request('GET', '/en/event-actions/competition/' . self::EVENT, server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
        self::assertResponseIsSuccessful();
        self::assertSame($card, $path($menu->filter('[data-online-control-link]')), 'the ⋯ menu');
    }

    /**
     * @return list<string> its words - the button of the closed question has none until it asks
     */
    private static function solid(Crawler $crawler): array
    {
        return array_values(array_filter($crawler->filter('[data-event-manage] .btn-primary')->each(static fn (Crawler $button): string => $button->text())));
    }

    private static function cardsFirst(Crawler $crawler): bool
    {
        return $crawler->filter('[data-online-host], [data-event-now]')->first()->attr('data-event-now') === null;
    }

    private function move(Connection $database, string $start): void
    {
        $database->executeStatement("UPDATE competition_round SET starts_at = {$start} + CASE WHEN id = :second THEN INTERVAL '1 hour' ELSE INTERVAL '0' END WHERE competition_id = :event AND name <> 'Next week'", ['second' => self::SECOND, 'event' => self::EVENT]);
        $database->executeStatement("UPDATE competition SET date_from = {$start}, date_to = {$start} WHERE id = :event AND date_from IS NOT NULL", ['event' => self::EVENT]);
    }

    private function clock(Connection $database, string $roundId, string $status, int $minutesAgo): void
    {
        $started = TestClock::now()->modify(sprintf('%+d minutes', -$minutesAgo));
        $database->executeStatement('UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = :started, stopwatch_first_started_at = :started, stopwatch_stopped_at = :stopped WHERE id = :id', [
            'id' => $roundId,
            'status' => $status,
            'started' => $started->format('Y-m-d H:i:s'),
            'stopped' => $status === 'stopped' ? $started->modify('+60 minutes')->format('Y-m-d H:i:s') : null,
        ]);
    }

    private function controlRoomOf(Crawler $overview): null|string
    {
        return $overview->filter('[data-host-control-room]')->attr('data-host-control-room');
    }

    private function database(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
