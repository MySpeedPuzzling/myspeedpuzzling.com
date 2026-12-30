<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The personal links of the Online Test Cup (docs/features/online-competitions/README.md §5.4, stream C1): the links
 * page (online_links), its CSV (online_links_csv) and QR sheet (online_links_qr_sheet), and "New link"
 * (online_link_regenerate), "Create the missing links" (online_links_generate). Olivia (linked to PLAYER_REGULAR) and
 * Arthur have links; Nora, going without one, is counted as missing one - opening any of the three (or the internal
 * API's list) never gives it: a GET writes nothing. Every page is a secret: never cached.
 */
final class OnlineLinksControllerTest extends WebTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string LINKS = '/en/online-competitions/' . self::COMPETITION . '/links';
    private const string REMOVED = '018d0050-0000-0000-0000-0000000002c1';
    private const string WAITLISTED = '018d0050-0000-0000-0000-0000000002c2';

    public function testEverybodyGoingIsListedWithTheirLink(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        self::assertNull($this->token($browser, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN));

        $crawler = $browser->request('GET', self::LINKS);

        self::assertResponseIsSuccessful();
        self::assertNeverCached($browser);

        // By name; Nora - added after the links were made - is listed without one: opening the page gives none
        self::assertNull($this->token($browser, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN));
        self::assertSame([
            OnlineRoundsFixture::PARTICIPANT_ANONYMOUS => 'http://localhost/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS,
            OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN => '',
            OnlineRoundsFixture::PARTICIPANT_CONNECTED => 'http://localhost/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED,
        ], $this->links($crawler));
        self::assertSame('No link yet', $this->row($crawler, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN)->filter('[data-online-link-missing]')->text());
        self::assertStringContainsString('1 person who is going has no personal link yet.', $crawler->filter('[data-online-links-missing]')->text());

        $crawler->filter('[data-online-link]')->each(static function (Crawler $row): void {
            $id = (string) $row->attr('data-online-link');
            $name = $row->filter('[data-online-link-name]')->text();

            // Every button says whose link it is
            if ($row->filter('[data-online-link-url]')->count() === 0) {
                // A row without a link: no QR, "Create link" for just this person
                self::assertCount(0, $row->filter('[data-online-link-qr]'));
                self::assertSame('Create link for ' . $name, $row->filter('[data-online-link-regenerate]')->attr('aria-label'));

                return;
            }

            // No QR drawn on the page (hundreds of rows) - each row opens its own card of the QR sheet
            self::assertCount(0, $row->filter('svg'));
            self::assertSame(self::LINKS . '/qr-sheet?participant=' . $id, $row->filter('[data-online-link-qr]')->attr('href'));
            self::assertSame('QR code of the personal link of ' . $name, $row->filter('[data-online-link-qr]')->attr('aria-label'));
            self::assertSame('Copy the personal link of ' . $name, $row->filter('[data-online-link-copy]')->attr('aria-label'));
            self::assertSame('New link for ' . $name, $row->filter('[data-online-link-regenerate]')->attr('aria-label'));
            self::assertSame('csrf-token', $row->filter('form input[name="_token"]')->attr('value'));
        });

        // The round uses online timing; the CSV and the QR sheet are one click away
        self::assertSame('on', $crawler->filter('[data-online-round="' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '"]')->attr('data-online'));
        // ...and it is started from here: "Start timer" opens the control room
        $start = $crawler->filter('[data-online-round="' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '"] [data-online-round-start-timer]');
        self::assertSame('Start timer', $start->text());
        self::assertSame('/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/control', parse_url((string) $start->attr('href'), PHP_URL_PATH));
        self::assertSame(self::LINKS . '.csv', $crawler->filter('[data-online-links-csv]')->attr('href'));
        self::assertSame(self::LINKS . '/qr-sheet', $crawler->filter('[data-online-links-qr-sheet]')->attr('href'));

        // A second view writes nothing more
        $tokens = $this->tokens($browser);
        $browser->request('GET', self::LINKS);
        self::assertSame($tokens, $this->tokens($browser));

        // The intro names the camera only while a round films the puzzle
        self::assertStringContainsString("You send the links, we don't.", $crawler->filter('[data-online-links-intro]')->text());
        self::assertStringContainsString('the stopwatch, the camera and the Finished button', $crawler->filter('[data-online-links-intro]')->text());
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE online_round SET camera_mode = 'none' WHERE round_id IN (SELECT id FROM competition_round WHERE competition_id = :id)", ['id' => self::COMPETITION]);
        $simple = $browser->request('GET', self::LINKS);
        self::assertStringContainsString('the stopwatch and the Finished button', $simple->filter('[data-online-links-intro]')->text());
        self::assertStringNotContainsString('camera', $simple->filter('[data-online-links-intro]')->text());
    }

    /**
     * On the day the round's start is the page's one solid button; what is missing for it stands in its row
     */
    public function testOnTheDayTheStartIsTheSolidButtonAndTheRowSaysWhatIsMissing(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->connection($browser)->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '5 hours' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);

        $crawler = $browser->request('GET', self::LINKS);
        $row = $crawler->filter('[data-online-round="' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '"]');

        self::assertSame('due', $row->attr('data-online-phase'));
        self::assertCount(1, self::mainButtons($crawler));
        self::assertCount(1, $row->filter('a.btn-primary[data-online-round-start-timer]'));
        self::assertSame('1 person going is not entered in this round yet', $row->filter('[data-online-round-not-entered] a')->text());
        self::assertStringContainsString('filter=out:' . OnlineRoundsFixture::ROUND_ONLINE_SOLO, urldecode((string) $row->filter('[data-online-round-not-entered] a')->attr('href')));
        self::assertSame('1 person has no link yet', $row->filter('[data-online-round-missing-links] a')->text());
        self::assertCount(1, $crawler->filter((string) $row->filter('[data-online-round-missing-links] a')->attr('href') . ' [data-online-links-generate]'));
    }

    /**
     * B4 "no silent gaps": the next round says who finished the earlier one today and is not in it - a count and the way to
     * its tab of the participants sheet, first; "Nobody is in" stays, "not entered" only when it counts more people
     */
    public function testTheNextRoundSaysWhoFinishedTheEarlierOneAndIsNotInIt(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $connection = $this->connection($browser);
        $first = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
        $pairs = '018d0050-0000-0000-0000-0000000007a1';
        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = " . TestClock::SQL_NOW . " - INTERVAL '2 hours', stopwatch_status = 'running', stopwatch_started_at = " . TestClock::SQL_NOW . " - INTERVAL '2 hours' WHERE id = :id",
            ['id' => $first],
        );
        $connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category, timezone) SELECT :id, competition_id, 'Pairs 1', 60, " . TestClock::SQL_NOW . " + INTERVAL '2 hours', 'pairs-1', 'duo', timezone FROM competition_round WHERE id = :first",
            ['id' => $pairs, 'first' => $first],
        );
        $connection->executeStatement(
            'INSERT INTO online_round SELECT (jsonb_populate_record(o, jsonb_build_object(\'id\', CAST(:new AS text), \'round_id\', CAST(:round AS text)))).* FROM online_round o WHERE o.round_id = :first',
            ['new' => '018d0050-0000-0000-0000-0000000007a2', 'round' => $pairs, 'first' => $first],
        );
        // Olivia and Arthur have official times of the solo round
        $connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 3000 WHERE round_id = :id', ['id' => $first]);

        $crawler = $browser->request('GET', self::LINKS);
        $row = $crawler->filter('[data-online-round="' . $pairs . '"]');

        self::assertSame('2', $row->filter('[data-online-round-gap]')->attr('data-online-round-gap'));
        self::assertSame('2 people who finished Online Round are not in Pairs 1 · Add them', trim($row->filter('[data-online-round-gap]')->text()));
        // One whole-line link, like the lines beside it
        self::assertSame(trim($row->filter('[data-online-round-gap]')->text()), trim($row->filter('[data-online-round-gap] > a[data-online-round-gap-add]')->text()));
        $gapHref = $row->filter('[data-online-round-gap-add]')->attr('href');
        parse_str((string) parse_url((string) $gapHref, PHP_URL_QUERY), $query);
        self::assertSame($pairs, $query['tab'] ?? null);
        // The earlier round says nothing of it
        self::assertCount(0, $crawler->filter('[data-online-round="' . $first . '"] [data-online-round-gap]'));
        $lines = static fn (Crawler $row): array => $row->filter('[data-online-round-gap], [data-online-round-empty], [data-online-round-not-entered]')
            ->each(static fn (Crawler $line): string => $line->attr('data-online-round-gap') !== null ? 'gap' : ($line->attr('data-online-round-empty') !== null ? 'empty' : 'not-entered'));

        // Nobody is in the round yet: that is said too, after the gap
        self::assertSame(['gap', 'empty'], $lines($row));

        // Olivia is in: Arthur finished the solo round, Nora is going and in no round - the gap and the "not entered" line
        // One pair, Olivia first and her partner later
        $connection->executeStatement("INSERT INTO competition_team (id, round_id) VALUES ('018d0050-0000-0000-0000-0000000007a5', :round)", ['round' => $pairs]);
        $enter = static function (string $participant, string $id) use ($connection, $pairs): void {
            $connection->executeStatement(
                "INSERT INTO competition_participant_round (id, participant_id, round_id, team_id, result_did_not_start) VALUES (:id, :participant, :round, '018d0050-0000-0000-0000-0000000007a5', false)",
                ['id' => $id, 'participant' => $participant, 'round' => $pairs],
            );
        };
        $enter(OnlineRoundsFixture::PARTICIPANT_CONNECTED, '018d0050-0000-0000-0000-0000000007a3');
        $row = $browser->request('GET', self::LINKS)->filter('[data-online-round="' . $pairs . '"]');
        // "Not entered" first, the gap as a part of them - never two counts that read like three people
        self::assertSame(['not-entered', 'gap'], $lines($row));
        self::assertSame('2 people going are not entered in this round yet', $row->filter('[data-online-round-not-entered]')->text());
        self::assertSame('1 of them finished Online Round · Add them', $row->filter('[data-online-round-gap]')->text());
        self::assertSame('1', $row->filter('[data-online-round-gap]')->attr('data-online-round-gap'));
        self::assertSame($gapHref, $row->filter('[data-online-round-gap-add]')->attr('href'));

        // Nora too: everybody not entered finished the solo round, so the gap says it all
        $enter(OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, '018d0050-0000-0000-0000-0000000007a4');
        $row = $browser->request('GET', self::LINKS)->filter('[data-online-round="' . $pairs . '"]');
        self::assertSame(['gap'], $lines($row));
    }

    /**
     * Nobody is going: getting people in is the solid button, the start stays possible. And the event's join link is the
     * Overview's card: turned on and off here, its settings behind ⋯
     */
    public function testWithNobodyGoingThePeopleComeFirstAndTheJoinLinkIsNamed(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $connection = $this->connection($browser);
        $card = $browser->request('GET', self::LINKS)->filter('#online-join-link');
        self::assertSame('off', $card->attr('data-online-join-link'));
        self::assertStringStartsWith('Join link Off. Turn it on', $card->text());
        $browser->submit($card->selectButton('Turn on')->form());
        // Back on this page, at the card
        self::assertResponseRedirects(self::LINKS . '#online-join-link', 303);
        $card = $browser->followRedirect()->filter('#online-join-link');
        self::assertSame('on', $card->attr('data-online-join-link'));
        self::assertCount(1, $card->filter('#online-join-link-qr > svg'));
        $settings = (string) $card->filter('[data-join-link-settings]')->attr('href');
        self::assertStringStartsWith('/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/settings?', $settings);
        self::assertStringEndsWith('#online-join-link', $settings);
        self::assertCount(2, $card->filter('[data-mng-confirm]'), 'New link and Turn off ask first');

        $connection->executeStatement("UPDATE competition SET online_join_token = 'JoinTokenOfTheLinksTest1' WHERE id = :id", ['id' => self::COMPETITION]);
        $connection->executeStatement("UPDATE competition_participant SET source = 'join_link' WHERE id = :id", ['id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $connection->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '5 hours' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $crawler = $browser->request('GET', self::LINKS);
        self::assertStringContainsString('1 person joined through the link.', $crawler->filter('#online-join-link')->text());
        self::assertStringEndsWith('/join/JoinTokenOfTheLinksTest1', $crawler->filter('#online-join-link [data-join-link-url]')->text());
        self::assertCount(0, $crawler->filter('[data-online-round-empty]'));

        $connection->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE competition_id = :id', ['id' => self::COMPETITION]);
        $crawler = $browser->request('GET', self::LINKS);
        self::assertSame(['Open the participants sheet'], self::mainButtons($crawler)->each(static fn (Crawler $button): string => trim($button->text())));
        self::assertCount(1, $crawler->filter('a.btn-outline-primary[data-online-round-start-timer]'));
        $empty = $crawler->filter('[data-online-round-empty] a');
        self::assertSame('Nobody is in this round yet', $empty->text());
        // The round's own tab: somebody added under "People" would not be in the round
        self::assertStringContainsString('tab=' . OnlineRoundsFixture::ROUND_ONLINE_SOLO, (string) $empty->attr('href'));

        // The same on the Round Stopwatch, whose start stays
        $stopwatch = $browser->request('GET', '/en/manage-round-stopwatch/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertSame('Nobody is in this round yet Open the participants sheet', $stopwatch->filter('[data-online-ready-target="nobody"]:not([hidden])')->text());
        self::assertStringContainsString('tab=' . OnlineRoundsFixture::ROUND_ONLINE_SOLO, (string) $stopwatch->filter('[data-online-ready-target="nobody"] a')->attr('href'));
        self::assertCount(1, $stopwatch->filter('[data-online-ready-target="count"][hidden]'));
        self::assertCount(1, $stopwatch->filter('form input[name="countdown"][value="10"]'));
    }

    public function testTheLinkedProfileIsShownTheWayTheParticipantsSheetShowsIt(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        // The player card opens for a proven link only, not for a name somebody picked from the list
        foreach (['claim' => null, 'organiser' => '/en/puzzler-card/' . PlayerFixture::PLAYER_REGULAR] as $via => $card) {
            $this->connection($browser)->executeStatement(
                'UPDATE competition_participant SET connected_via = :via, online_link_confirmed_at = NULL WHERE id = :id',
                ['via' => $via, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED],
            );
            $link = $this->row($browser->request('GET', self::LINKS), OnlineRoundsFixture::PARTICIPANT_CONNECTED)->filter('[data-online-link-profile] a');
            self::assertSame($card, $link->attr('data-player-card'), $via);
        }

        $crawler = $browser->request('GET', self::LINKS);
        $profile = $this->row($crawler, OnlineRoundsFixture::PARTICIPANT_CONNECTED)->filter('[data-online-link-profile]');
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME . ' #PLAYER1', $profile->text());
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, $profile->filter('a')->attr('href'));
        // Nobody linked: nothing to say
        self::assertCount(0, $this->row($crawler, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS)->filter('[data-online-link-profile]'));

        // The viewer blocks Olivia's player: the row stays, the profile's identity does not
        $this->connection($browser)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES ('018d0050-0000-0000-0000-0000000009c1', :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['blocker' => PlayerFixture::PLAYER_ADMIN, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );

        $crawler = $browser->request('GET', self::LINKS);
        $profile = $this->row($crawler, OnlineRoundsFixture::PARTICIPANT_CONNECTED)->filter('[data-online-link-profile]');
        self::assertSame('Linked to a MySpeedPuzzling profile', $profile->text());
        self::assertCount(0, $profile->filter('a'));
        self::assertSame('Olivia Online', $this->row($crawler, OnlineRoundsFixture::PARTICIPANT_CONNECTED)->filter('[data-online-link-name]')->text());
    }

    public function testRemovedAndWaitlistedPeopleGetNoLink(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->addPeopleWhoDoNotCompete($browser);

        $crawler = $browser->request('GET', self::LINKS);

        self::assertCount(3, $crawler->filter('[data-online-link]'));
        self::assertCount(0, $crawler->filter('[data-online-link="' . self::REMOVED . '"]'));
        self::assertCount(0, $crawler->filter('[data-online-link="' . self::WAITLISTED . '"]'));
        self::assertStringContainsString('1 person on the waitlist gets their link once they have a spot.', $crawler->filter('[data-online-links-waitlisted]')->text());
        self::assertNull($this->token($browser, self::REMOVED));
        self::assertNull($this->token($browser, self::WAITLISTED));
    }

    public function testAnEventWithoutOnlineTimingListsItsRoundsAndNoLinks(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        // In person: no online timing at all
        $crawler = $browser->request('GET', '/en/online-competitions/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP . '/links');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-online-rounds-in-person]'));
        self::assertCount(0, $crawler->filter('[data-online-links]'));

        // Online, but no round uses online timing yet: the round's set-up, no links made
        $this->connection($browser)->executeStatement('DELETE FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        $crawler = $browser->request('GET', self::LINKS);
        self::assertResponseIsSuccessful();
        self::assertSame('off', $crawler->filter('[data-online-round="' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '"]')->attr('data-online'));
        self::assertSame('Set up', trim($crawler->filter('[data-online-round-settings-link]')->text()));
        self::assertStringStartsWith('/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/settings?return=', (string) $crawler->filter('[data-online-round-settings-link]')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-online-links]'));
        self::assertNull($this->token($browser, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN));
    }

    /**
     * "Stage and spectators" (venue-parts.md §3 "As built: A0"): the way to the Stage and the event's three switches, all
     * off until a host turns one on; each row turns one and keeps the others; an expired form changes nothing
     */
    public function testTheStageCardTurnsOneSwitchAtATime(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::LINKS);
        $card = $crawler->filter('[data-online-stage-card]');
        self::assertCount(1, $card);
        self::assertStringEndsWith('/online-competitions/' . self::COMPETITION . '/stage', (string) $card->filter('a[data-online-stage-open]')->attr('href'));
        self::assertSame(
            ['spectators' => 'false', 'broadcast' => 'false', 'screen_share' => 'false'],
            array_combine($card->filter('[data-online-stage-switch]')->each(static fn (Crawler $row): string => (string) $row->attr('data-online-stage-switch')), $card->filter('[data-online-stage-switch]')->each(static fn (Crawler $row): string => (string) $row->attr('data-on'))),
        );
        $spectators = $card->filter('[data-online-stage-switch="spectators"]');
        self::assertSame('Allow spectators', $spectators->filter('.mng-setting-name')->text());
        // The value keeps line breaks (white-space: pre-line): no white space of the template around its words
        self::assertSame('OffOnly the event\'s participants see the stage.', $spectators->filter('.mng-setting-value')->text(normalizeWhitespace: false));
        self::assertSame('Only the event\'s participants see the stage.', $spectators->filter('.mng-row-sub')->text());

        $settings = '/en/online-competitions/' . self::COMPETITION . '/stage/settings';
        $browser->request('POST', $settings, ['_token' => 'csrf-token', 'switch' => 'broadcast', 'on' => '1']);
        self::assertResponseStatusCodeSame(303);
        self::assertStringEndsWith('#online-stage-card', (string) $browser->getResponse()->headers->get('Location'));
        $browser->request('POST', $settings, ['_token' => 'csrf-token', 'switch' => 'screen_share', 'on' => '1']);
        $browser->request('POST', $settings, ['_token' => 'forged', 'switch' => 'spectators', 'on' => '1']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(
            ['spectators_allowed' => false, 'broadcast_enabled' => true, 'stage_screen_share' => true],
            array_map(static fn (mixed $value): bool => (bool) $value, (array) $this->connection($browser)->fetchAssociative('SELECT spectators_allowed, broadcast_enabled, stage_screen_share FROM online_stage_settings WHERE competition_id = :id', ['id' => self::COMPETITION])),
        );

        $crawler = $browser->request('GET', self::LINKS);
        self::assertSame('true', $crawler->filter('[data-online-stage-switch="broadcast"]')->attr('data-on'));
        self::assertSame('0', $crawler->filter('[data-online-stage-switch="broadcast"] input[name="on"]')->attr('value'), 'the button turns it off now');

        // Somebody who is no organiser of the event changes nothing
        self::ensureKernelShutdown();
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', $settings, ['_token' => 'csrf-token', 'switch' => 'broadcast', 'on' => '0']);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * "The lounge opens" (venue-parts.md §4 "As built: when it opens"): an event that never chose shows the rule it goes
     * by; a choice is kept and shown, an expired form, an unknown word and a stranger change nothing
     */
    public function testTheCardSaysWhenTheLoungeOpens(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $row = $browser->request('GET', self::LINKS)->filter('[data-online-stage-card] [data-online-lounge-opens]');
        self::assertSame('When the first round startsPeople meet there by voice, camera and chat.', $row->filter('.mng-setting-value')->text(normalizeWhitespace: false));
        self::assertSame(['finished', 'first_start', 'nobody'], $row->filter('input[name="opens"]')->extract(['value']));
        self::assertSame(['first_start'], $row->filter('input[name="opens"][checked]')->extract(['value']));
        $address = '/en/online-competitions/' . self::COMPETITION . '/lounge/opens';
        self::assertSame($address, $row->filter('form')->attr('action'));

        foreach ([['forged', 'nobody'], ['csrf-token', 'whenever'], ['csrf-token', 'finished']] as [$token, $opens]) {
            self::assertNull($this->loungeOpens($browser));
            $browser->request('POST', $address, ['_token' => $token, 'opens' => $opens]);
            self::assertResponseStatusCodeSame(303);
            self::assertStringEndsWith('#online-stage-card', (string) $browser->getResponse()->headers->get('Location'));
        }

        self::assertSame('finished', $this->loungeOpens($browser));
        $crawler = $browser->request('GET', self::LINKS);
        self::assertSame('finished', $crawler->filter('[data-online-lounge-opens]')->attr('data-online-lounge-opens'));
        self::assertSame(['finished'], $crawler->filter('input[name="opens"][checked]')->extract(['value']));
        self::assertStringContainsString('Saved. You can still close it by hand during the event.', $crawler->filter('body')->text());

        self::ensureKernelShutdown();
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', $address, ['_token' => 'csrf-token', 'opens' => 'nobody']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('finished', $this->loungeOpens($browser));
    }

    public function testOnlyTheEventsOrganisersSeeTheLinks(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::LINKS);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));

        self::ensureKernelShutdown();
        $browser = self::createClient();
        // PLAYER_WITH_STRIPE organises the Results Cup, not (yet) the Online Test Cup - no COMPETITION_EDIT here
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ([self::LINKS, self::LINKS . '.csv', self::LINKS . '/qr-sheet'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }

        // Now an organiser of the Online Test Cup too
        $this->connection($browser)->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ([self::LINKS, self::LINKS . '.csv', self::LINKS . '/qr-sheet'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }

        // A participant is no organiser
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::LINKS);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheCsvHasEveryLinkAndNoFormula(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->addPeopleWhoDoNotCompete($browser);
        // A name somebody typed to be run by a spreadsheet
        $this->connection($browser)->executeStatement(
            "UPDATE competition_participant SET name = '=HYPERLINK(\"http://example.com\",\"Arthur\")' WHERE id = :id",
            ['id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );

        $browser->request('GET', self::LINKS . '.csv');

        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        self::assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertNeverCached($browser);
        self::assertStringContainsString('attachment; filename=online-test-cup-personal-links.csv', (string) $response->headers->get('Content-Disposition'));

        $csv = (string) $response->getContent();
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr($csv, 3))));
        // Nora has no link yet: not in the CSV - and downloading it gave her none
        self::assertNull($this->token($browser, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN));

        // Links without a language (stream RP): each participant's page speaks their own, never the organiser's page's
        self::assertSame([
            ['Name', 'Personal link'],
            // Text, never a formula
            ['\'=HYPERLINK("http://example.com","Arthur")', 'http://localhost/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS],
            ['Olivia Online', 'http://localhost/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED],
        ], $lines);

        // The same from the Czech links page
        $browser->request('GET', '/online-souteze/' . self::COMPETITION . '/odkazy.csv');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('http://localhost/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('/soutezit/', (string) $browser->getResponse()->getContent());
    }

    public function testTheQrSheetHasACardForEverybodyGoing(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->addPeopleWhoDoNotCompete($browser);

        $crawler = $browser->request('GET', self::LINKS . '/qr-sheet');

        self::assertResponseIsSuccessful();
        self::assertNeverCached($browser);
        // Everybody going with a link - Nora has none yet, and printing the sheet gives her none
        self::assertCount(2, $crawler->filter('[data-online-qr-card]'));
        self::assertSame('2 cards', $crawler->filter('[data-online-qr-count]')->text());
        self::assertCount(0, $crawler->filter('[data-online-qr-card="' . OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN . '"]'));

        $olivia = $crawler->filter('[data-online-qr-card="' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '"]');
        self::assertStringContainsString('Olivia Online', $olivia->text());
        self::assertSame('localhost/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, $olivia->filter('[data-online-qr-link]')->text());
        self::assertCount(1, $olivia->filter('svg'));
        self::assertSame('QR code of the personal link of Olivia Online', $olivia->filter('[role="img"]')->attr('aria-label'));

        // A heading and the landmarks of a page
        self::assertCount(1, $crawler->filter('h1'));
        self::assertCount(1, $crawler->filter('main [data-online-qr-card="' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '"]'));
        self::assertCount(1, $crawler->filter('header [data-online-qr-count]'));

        // One participant's card - a row's "QR code" on the links page
        $crawler = $browser->request('GET', self::LINKS . '/qr-sheet?participant=' . OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED], $crawler->filter('[data-online-qr-card]')->each(
            static fn (Crawler $card): string => (string) $card->attr('data-online-qr-card'),
        ));
        self::assertSame('1 card', $crawler->filter('[data-online-qr-count]')->text());
    }

    public function testViewingTheLinksCreatesNoLink(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $before = $this->tokens($browser);
        self::assertNull($before[OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);

        // The page, the CSV, the whole QR sheet and one card of it - all GETs, none of them writes
        foreach ([self::LINKS, self::LINKS . '.csv', self::LINKS . '/qr-sheet', self::LINKS . '/qr-sheet?participant=' . OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSame($before, $this->tokens($browser), $url . ' wrote a personal link');
        }
    }

    public function testTheMissingLinksAreCreatedWhenTheOrganiserAsks(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::LINKS);

        $browser->submit($crawler->filter('[data-online-links-missing] form')->form());

        self::assertResponseRedirects(self::LINKS, 303);
        $nora = $this->token($browser, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN);
        self::assertNotNull($nora);
        self::assertTrue(OnlineToken::looksValid($nora));
        // The links already given stay
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $this->token($browser, OnlineRoundsFixture::PARTICIPANT_CONNECTED));

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('1 person has a personal link now.', $crawler->filter('[data-flash="success"]')->text());
        self::assertSame('http://localhost/en/compete/' . $nora, $this->links($crawler)[OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);
        // Nobody misses one any more
        self::assertCount(0, $crawler->filter('[data-online-links-missing]'));

        // A forged token changes nothing
        $this->connection($browser)->executeStatement('UPDATE competition_participant SET online_token = NULL, online_token_created_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);
        $browser->request('POST', self::LINKS . '/create-missing', ['_token' => 'forged']);
        self::assertResponseRedirects(self::LINKS, 303);
        self::assertNull($this->token($browser, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN));

        // Another event's organiser cannot
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', self::LINKS . '/create-missing', ['_token' => 'csrf-token']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->token($browser, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN));
    }

    public function testANewLinkReplacesTheOldOne(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::LINKS);

        // The participant API's cached heartbeat lookup of the old link (OnlineAccessLight, contract §6)
        $light = self::getContainer()->get(OnlineAccessLight::class);
        $light->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertSame(OnlineRoundsFixture::PARTICIPANT_CONNECTED, $light->forToken(OnlineRoundsFixture::TOKEN_CONNECTED)->participantId);

        $browser->submit($this->row($crawler, OnlineRoundsFixture::PARTICIPANT_CONNECTED)->filter('form')->form());

        self::assertResponseRedirects(self::LINKS . '#participant-' . OnlineRoundsFixture::PARTICIPANT_CONNECTED, 303);
        $token = $this->token($browser, OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNotNull($token);
        self::assertNotSame(OnlineRoundsFixture::TOKEN_CONNECTED, $token);
        self::assertTrue(OnlineToken::looksValid($token));
        // Nobody else's link changed
        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->token($browser, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS));

        // Forgotten once the new link was committed - the next heartbeat on the old link reads it again
        try {
            self::getContainer()->get(OnlineAccessLight::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
            self::fail('the old link still counts');
        } catch (OnlineLinkNotFound) {
            // That it is unknown is kept on disk, for the next test too
            self::getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::unknownKey(OnlineRoundsFixture::TOKEN_CONNECTED));
        }

        $crawler = $browser->followRedirect();
        self::assertStringContainsString('Olivia Online has a new personal link. The old one no longer works.', $crawler->filter('[data-flash="success"]')->text());
        self::assertSame('participant-' . OnlineRoundsFixture::PARTICIPANT_CONNECTED, $crawler->filter('[data-event-manage]')->attr('data-organizer-landing-target-value'), 'the page lands on the person');
        self::assertSame('http://localhost/en/compete/' . $token, $this->links($crawler)[OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
    }

    public function testANewLinkIsRefusedWhileNoRoundUsesOnlineTiming(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', self::LINKS);
        $this->connection($browser)->executeStatement('DELETE FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);

        $browser->request('POST', self::LINKS . '/' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '/regenerate', ['_token' => 'csrf-token']);

        self::assertResponseRedirects(self::LINKS . '#participant-' . OnlineRoundsFixture::PARTICIPANT_CONNECTED, 303);
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $this->token($browser, OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        self::assertStringContainsString('No round of this event uses online timing', $browser->followRedirect()->filter('[data-flash="warning"]')->text());
    }

    public function testANewLinkNeedsTheFormsToken(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', self::LINKS);

        $browser->request('POST', self::LINKS . '/' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '/regenerate', ['_token' => 'forged']);

        self::assertResponseRedirects(self::LINKS . '#participant-' . OnlineRoundsFixture::PARTICIPANT_CONNECTED, 303);
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $this->token($browser, OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        self::assertStringContainsString('The page was open for too long', $browser->followRedirect()->filter('[data-flash="danger"]')->text());

        // Without any token
        $browser->request('POST', self::LINKS . '/' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '/regenerate');
        self::assertResponseRedirects();
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $this->token($browser, OnlineRoundsFixture::PARTICIPANT_CONNECTED));
    }

    public function testANewLinkOnlyForAParticipantOfTheEvent(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->addPeopleWhoDoNotCompete($browser);
        $browser->request('GET', self::LINKS);

        // Removed, or of another event: not found
        $browser->request('POST', self::LINKS . '/' . self::REMOVED . '/regenerate', ['_token' => 'csrf-token']);
        self::assertResponseStatusCodeSame(404);
        $browser->request('POST', self::LINKS . '/' . OfficialResultsFixture::PARTICIPANT_ANNA . '/regenerate', ['_token' => 'csrf-token']);
        self::assertResponseStatusCodeSame(404);

        // Waitlisted: said, nothing made
        $browser->request('GET', self::LINKS);
        $browser->request('POST', self::LINKS . '/' . self::WAITLISTED . '/regenerate', ['_token' => 'csrf-token']);
        self::assertResponseRedirects(self::LINKS . '#participant-' . self::WAITLISTED, 303);
        self::assertStringContainsString('Walter Waiting is on the waitlist', $browser->followRedirect()->filter('[data-flash="warning"]')->text());
        self::assertNull($this->token($browser, self::WAITLISTED));
    }

    /**
     * The links are secrets: no browser or proxy keeps a copy (Symfony adds its own directives for a session)
     */
    private static function assertNeverCached(KernelBrowser $browser): void
    {
        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');

        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    private function row(Crawler $crawler, string $participantId): Crawler
    {
        $row = $crawler->filter('[data-online-link="' . $participantId . '"]');
        self::assertCount(1, $row, $participantId);

        return $row;
    }

    /**
     * @return array<string, string> participant id => the link shown
     */
    private function links(Crawler $crawler): array
    {
        $links = [];

        $crawler->filter('[data-online-link]')->each(static function (Crawler $row) use (&$links): void {
            $url = $row->filter('[data-online-link-url]');
            $links[(string) $row->attr('data-online-link')] = $url->count() > 0 ? (string) $url->attr('value') : '';
        });

        return $links;
    }

    private function addPeopleWhoDoNotCompete(KernelBrowser $browser): void
    {
        $this->connection($browser)->executeStatement(
            "INSERT INTO competition_participant (id, name, competition_id, source, deleted_at) VALUES (:id, 'Rita Removed', :competition, 'imported', " . TestClock::SQL_NOW . ")",
            ['id' => self::REMOVED, 'competition' => self::COMPETITION],
        );
        $this->connection($browser)->executeStatement(
            "INSERT INTO competition_participant (id, name, competition_id, source, registration_status, registered_at) VALUES (:id, 'Walter Waiting', :competition, 'self_joined', 'waitlisted', " . TestClock::SQL_NOW . ")",
            ['id' => self::WAITLISTED, 'competition' => self::COMPETITION],
        );
    }

    private function token(KernelBrowser $browser, string $participantId): null|string
    {
        $token = $this->connection($browser)->fetchOne('SELECT online_token FROM competition_participant WHERE id = :id', ['id' => $participantId]);

        return is_string($token) ? $token : null;
    }

    /**
     * @return array<string, null|string>
     */
    private function tokens(KernelBrowser $browser): array
    {
        /** @var array<string, null|string> $tokens */
        $tokens = $this->connection($browser)->fetchAllKeyValue(
            'SELECT id, online_token FROM competition_participant WHERE competition_id = :competition ORDER BY id',
            ['competition' => self::COMPETITION],
        );

        return $tokens;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        $connection = $browser->getContainer()->get(Connection::class);

        return $connection;
    }

    private function loungeOpens(KernelBrowser $browser): null|string
    {
        $opens = $this->connection($browser)->fetchOne('SELECT online_lounge_opens FROM competition WHERE id = :id', ['id' => self::COMPETITION]);

        return is_string($opens) ? $opens : null;
    }

    /**
     * The solid buttons the page opens with - not the Save inside a row's closed "Edit"
     */
    private static function mainButtons(Crawler $crawler): Crawler
    {
        return $crawler->filter('[data-online-links-page] .btn-primary')->reduce(static fn (Crawler $button): bool => $button->closest('details:not([open])') === null);
    }
}
