<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Message\AddLeagueManager;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Message\LinkLeagueParticipant;
use SpeedPuzzling\Web\Message\MoveLeagueHome;
use SpeedPuzzling\Web\Message\RemoveLeagueManager;
use SpeedPuzzling\Web\Message\UnlinkLeagueParticipant;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\League\LeagueManagerAddition;
use SpeedPuzzling\Web\Value\League\LeagueRoundToAdd;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What a league's manager sees and does (docs/features/leagues/managers.md) - which routes they may open at all is
 * LeagueManagerRightsMatrixTest. PLAYER_REGULAR manages the Brookfield pairs league; its series is PLAYER_WITH_STRIPE's.
 */
final class LeagueManagersTest extends WebTestCase
{
    private const string MANAGER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LEAGUE = LeagueFixture::LEAGUE_PAIRS;
    private const string MANAGE = '/en/manage-league/' . self::LEAGUE;

    private KernelBrowser $browser;
    private Connection $database;
    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
    }

    public function testTheHomesTeamAddsAndRemovesAManager(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);
        // An organiser of the home: their own league, nothing to say about managing it
        $page = $this->browser->request('GET', '/en/my-leagues');
        self::assertCount(1, $page->filter('[data-league-list-item="' . self::LEAGUE . '"]'));
        self::assertCount(0, $page->filter('[data-league-list-managed]'));
        self::assertStringContainsString('btn-primary', (string) $page->filter('[data-league-new-link]')->attr('class'));

        $page = $this->browser->request('GET', self::MANAGE . '/settings');
        self::assertCount(0, $page->filter('[data-league-manager]'));

        self::assertNull($page->filter('[data-league-managers-add]')->attr('open'));

        // Nobody chosen: said at the field, the form open. Then somebody new, then the same again with an organiser of the home - said in the section
        foreach (['' => 'Choose somebody to add first.', self::MANAGER => 'Added as a manager. We do not send them a message - tell them to open Events → Your leagues and rankings.', self::MANAGER . ',' . self::OWNER => 'Already a manager - nothing changed.'] as $players => $told) {
            $form = $page->filter('[data-league-managers-add] form')->form();
            $form['add_league_managers_form[players]'] = (string) $players;
            $this->browser->submit($form);
            self::assertResponseRedirects(self::MANAGE . '/settings', 303);
            $page = $this->browser->followRedirect();
            self::assertStringContainsString($told, $page->filter('#managed-by')->text());
            self::assertSame($players === '' ? '' : null, $page->filter('[data-league-managers-add]')->attr('open'));
            self::assertSame($players === '' ? 'add-manager' : 'managed-by', $page->filter('[data-organizer-landing-target-value]')->attr('data-organizer-landing-target-value'));
        }

        self::assertStringContainsString('Already one of its organisers and can manage the league anyway - not added.', $page->filter('#managed-by')->text());
        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->database->fetchFirstColumn('SELECT player_id FROM league_manager WHERE league_id = :id', ['id' => self::LEAGUE]));
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $page->filter('[data-league-manager]')->text());
        $line = $this->browser->request('GET', self::MANAGE)->filter('[data-league-managed-by-line]')->text();
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $line);
        self::assertStringContainsString('Add or remove people', $line);

        $page = $this->browser->request('GET', self::MANAGE . '/settings');
        $this->browser->submit($page->filter('[data-league-manager] form')->form());
        self::assertResponseRedirects(self::MANAGE . '/settings', 303);
        self::assertSame(0, $this->managers());
        self::assertStringContainsString('Manager removed.', $this->browser->followRedirect()->filter('[data-league-managers-told]')->text());
    }

    public function testOnlyTheHomesTeamDecidesWhoManages(): void
    {
        $this->addTheManager();

        try {
            $this->messageBus->dispatch(new AddLeagueManager(self::LEAGUE, PlayerFixture::PLAYER_WITH_FAVORITES, self::MANAGER));
            self::fail('LeagueAccessDenied expected');
        } catch (LeagueAccessDenied) {
            self::assertSame(1, $this->managers());
        }

        try {
            $this->messageBus->dispatch(new RemoveLeagueManager(self::LEAGUE, self::MANAGER, self::MANAGER));
            self::fail('LeagueAccessDenied expected');
        } catch (LeagueAccessDenied) {
            self::assertSame(1, $this->managers());
        }

        // Nobody that exists, and nothing twice
        self::assertSame(LeagueManagerAddition::UnknownPlayer, $this->messageBus->dispatch(new AddLeagueManager(self::LEAGUE, '018d0000-0000-0000-0000-00000000ffff', self::OWNER))->last(HandledStamp::class)?->getResult());
        self::assertSame(1, $this->managers());
    }

    /**
     * Every link of the pages a manager reaches opens for them, and every form of them is theirs to send: no way into what
     * is the event's or the home's.
     */
    public function testNoPageOfTheLeagueLeadsAManagerIntoARefusal(): void
    {
        $this->addTheManager();
        // A draft league offers its wizard too - and one whose nights wait has the most to press
        $this->database->executeStatement('UPDATE league SET published_at = NULL WHERE id = :id', ['id' => self::LEAGUE]);
        TestingLogin::asPlayer($this->browser, self::MANAGER);

        $page = $this->browser->request('GET', '/en/my-leagues');
        self::assertStringContainsString('You manage this league', $page->filter('.mng-row:has([data-league-list-item="' . self::LEAGUE . '"]) [data-league-list-managed]')->text());
        self::assertStringContainsString('btn-outline-secondary', (string) $page->filter('[data-league-new-link]')->attr('class'));
        $links = [];
        $actions = [];

        foreach (['', '/weeks', '/teams', '/teams/' . LeagueFixture::ENTRANT_CORNER_CREW, '/divisions', '/puzzles', '/puzzle-plan', '/settings'] as $path) {
            $page = $this->browser->request('GET', self::MANAGE . $path);
            self::assertResponseIsSuccessful($path);

            foreach ($page->filter('main a[href], [data-league-manage] a[href]')->each(static fn (Crawler $link): string => (string) $link->attr('href')) as $href) {
                $links[explode('#', $href)[0]] ??= $path;
            }

            foreach ($page->filter('[data-league-manage] form, [data-league-manage] [formaction]')->each(static fn (Crawler $form): string => (string) ($form->attr('formaction') ?? $form->attr('action'))) as $action) {
                $actions[$action] ??= $path;
            }
        }

        unset($links['']);
        $refused = [];

        foreach ($links as $href => $path) {
            if (str_starts_with((string) $href, '/') === false && str_starts_with((string) $href, 'http://localhost') === false) {
                continue;
            }

            $this->browser->request('GET', (string) $href);

            if ($this->browser->getResponse()->getStatusCode() >= 400) {
                $refused[] = $path . ' -> ' . $href;
            }
        }

        self::assertSame([], $refused);
        self::assertNotEmpty($actions);

        foreach (array_keys($actions) as $action) {
            self::assertDoesNotMatchRegularExpression('~/(delete|managers|roster)(/|$)|league-wizard|manage-event|manage-series|organization~', (string) $action);
        }
    }

    public function testAManagersSettingsKeepTheHomeAndTheLogo(): void
    {
        $this->addTheManager();
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        // A series of the manager's own: the league may not follow them there
        $ownSeries = $this->database->fetchOne('SELECT id FROM competition_series WHERE id <> :home ORDER BY id LIMIT 1', ['home' => LeagueFixture::SERIES_BROOKFIELD]);
        self::assertIsString($ownSeries);
        $this->database->update('competition_series', ['added_by_player_id' => self::MANAGER], ['id' => $ownSeries]);

        $page = $this->browser->request('GET', self::MANAGE . '/settings');
        self::assertCount(0, $page->filter('[name="league_settings_form[home]"], [name="league_settings_form[logo]"], [data-league-managers-add], [data-league-manager] form, [data-league-delete], [data-league-managed-by-change]'));
        self::assertCount(1, $page->filter('[data-league-manager]'));
        self::assertStringContainsString('You manage this league', $page->filter('[data-league-managers]')->text());
        self::assertSame(2, substr_count($page->filter('[data-league-manage]')->text(), 'Set by the organisers of ' . LeagueFixture::SERIES_BROOKFIELD_NAME . '.'));

        $form = $page->filter('[data-league-settings-save]')->form();
        $form['league_settings_form[name]'] = 'Brookfield Pairs, renamed';
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(['Brookfield Pairs, renamed', LeagueFixture::SERIES_BROOKFIELD], array_values((array) $this->database->fetchAssociative('SELECT name, series_id FROM league WHERE id = :id', ['id' => self::LEAGUE])));

        // Sent by hand all the same
        $values = $form->getPhpValues();
        self::assertIsArray($values['league_settings_form']);
        $values['league_settings_form']['home'] = 'series:' . $ownSeries;
        $this->browser->request('POST', self::MANAGE . '/settings', $values);
        self::assertSame(LeagueFixture::SERIES_BROOKFIELD, $this->database->fetchOne('SELECT series_id FROM league WHERE id = :id', ['id' => self::LEAGUE]));
    }

    public function testAManagerEntersAndPublishesTheResultsOfANight(): void
    {
        $this->addTheManager();
        $roundId = LeagueFixture::round('a', 'competitive', 5);
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $page = $this->browser->request('GET', self::MANAGE . '/weeks');
        $night = $page->filter('[data-league-week-round="' . $roundId . '"]');

        // Its results, not its day or start
        self::assertCount(0, $night->filter('[data-league-week-round-day], [data-league-week-round-time], [data-league-results-desk]'));
        $live = $this->browser->request('GET', (string) $night->filter('[data-league-enter-times]')->attr('href'));
        self::assertResponseIsSuccessful();
        // The way back to the league stands there from the start: the page's script shows an organiser's only
        self::assertCount(1, $live->filter('a.lr-icon-btn[href="' . self::MANAGE . '/weeks"]:not([hidden])'));

        $this->browser->request('GET', '/en/official-results/rounds/' . $roundId . '?viewer=1');
        $state = $this->json();
        self::assertSame(['playerId' => self::MANAGER, 'organiser' => false, 'leagueOnly' => true], $state['viewer']);
        self::assertIsArray($state['rounds']);
        self::assertContains($roundId, array_column($state['rounds'], 'id'));

        // The event's rounds outside the league are not told
        $this->database->executeStatement('DELETE FROM league_week_round WHERE round_id = :round', ['round' => LeagueFixture::round('a', 'competitive', 4)]);
        $this->browser->request('GET', '/en/official-results/rounds/' . $roundId);
        $rounds = $this->json()['rounds'];
        self::assertIsArray($rounds);
        self::assertNotContains(LeagueFixture::round('a', 'competitive', 4), array_column($rounds, 'id'));
        self::assertCount(count($state['rounds']) - 1, $rounds);

        $button = $night->filter('[data-league-night-publish="publish"]');
        self::assertSame('league-night-results', $button->attr('form'));
        // Which night, by its full name - its division and time included -, how many results, and who then sees what
        self::assertMatchesRegularExpression('/^Publish .+, Competitive, \w{3}, .+\d{2}:\d{2}\?$/', (string) $button->attr('data-mng-confirm'));
        self::assertMatchesRegularExpression('/^\d+ of \d+ pairs ha(s|ve) a result\. The results, with the names of the pairs and their members, become public\. Players with a finished result get one message\.$/', (string) $button->attr('data-mng-confirm-text'));
        // A result is still missing: said with the count, and again on the button that does it
        $this->database->executeStatement('UPDATE competition_team SET result_seconds = NULL, result_puzzles = NULL WHERE id = (SELECT id FROM competition_team WHERE round_id = :id ORDER BY id LIMIT 1)', ['id' => LeagueFixture::round('b', 'competitive', 5)]);
        $partly = $this->browser->request('GET', self::MANAGE . '/weeks')->filter('[data-league-week-round="' . LeagueFixture::round('b', 'competitive', 5) . '"] [data-league-night-publish="publish"]');
        self::assertStringStartsWith('3 of 4 pairs have a result.', (string) $partly->attr('data-mng-confirm-text'));
        self::assertSame('Publish 3 of 4', $partly->attr('data-mng-confirm-yes'));
        $token = $page->filter('#league-night-results input[name="_token"]')->attr('value');
        $this->browser->request('POST', (string) $button->attr('formaction'), ['_token' => $token, 'publish' => '1', 'return' => self::MANAGE . '/weeks']);
        self::assertResponseRedirects(self::MANAGE . '/weeks', 303);
        self::assertTrue($this->isPublished($roundId));

        // The page opens at the night and names it; nobody is told twice
        $page = $this->browser->followRedirect();
        self::assertSame('night-' . $roundId, $page->filter('[data-organizer-landing-target-value]')->attr('data-organizer-landing-target-value'));
        self::assertCount(1, $page->filter('#night-' . $roundId));
        self::assertMatchesRegularExpression('/Published: .+, Competitive, \w{3}, [^:]+\./', $page->filter('[data-flash="success"]')->text());
        $button = $page->filter('[data-league-week-round="' . $roundId . '"] [data-league-night-publish="unpublish"]')->first();
        $this->browser->request('POST', (string) $button->attr('formaction'), ['_token' => $token, 'publish' => '0']);
        self::assertResponseStatusCodeSame(303);
        self::assertFalse($this->isPublished($roundId));
        $again = $this->browser->request('GET', self::MANAGE)->filter('#night-' . $roundId . ' [data-league-night-publish="publish"]')->attr('data-mng-confirm-text');
        self::assertStringContainsString('Players who got a message before get no other one.', (string) $again);

        // A round of the same organiser that is not in the league
        $this->browser->request('POST', self::MANAGE . '/nights/' . OfficialResultsFixture::ROUND_PAIRS . '/results', ['_token' => $token, 'publish' => '1']);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->isPublished(OfficialResultsFixture::ROUND_PAIRS));
    }

    /**
     * Results alone, like a referee: tables and who advances are the event's
     */
    public function testAManagerRecordsAResultButNoTableAndNoQualification(): void
    {
        $this->addTheManager();
        $roundId = LeagueFixture::round('a', 'competitive', 5);
        $teamId = $this->database->fetchOne('SELECT id::text FROM competition_team WHERE round_id = :round AND result_seconds IS NOT NULL ORDER BY id LIMIT 1', ['round' => $roundId]);
        self::assertIsString($teamId);
        // One time for the round, not one per puzzle
        $this->database->executeStatement('UPDATE competition_team SET result_puzzles = NULL WHERE id = :id', ['id' => $teamId]);
        $before = $this->database->fetchAssociative('SELECT table_number, qualified_at, result_seconds FROM competition_team WHERE id = :id', ['id' => $teamId]);
        self::assertIsArray($before);
        self::assertIsInt($before['result_seconds']);
        TestingLogin::asPlayer($this->browser, self::MANAGER);

        $change = static fn (string $field, mixed $from, mixed $to): array => ['clientChangeId' => Uuid::uuid7()->toString(), 'entry' => 'team:' . $teamId, 'field' => $field, 'from' => $from, 'to' => $to];
        $this->browser->request('POST', '/en/official-results/rounds/' . $roundId . '/changes', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode(['changes' => [
            $change('table_number', $before['table_number'], 77),
            $change('qualified', false, true),
            $change('result', ['seconds' => $before['result_seconds']], ['seconds' => $before['result_seconds'] + 61]),
        ]], JSON_THROW_ON_ERROR));

        $outcomes = $this->json()['outcomes'];
        self::assertIsArray($outcomes);
        self::assertSame(['rejected', 'rejected', 'applied'], array_column($outcomes, 'status'));
        self::assertSame(
            [...$before, 'result_seconds' => $before['result_seconds'] + 61],
            $this->database->fetchAssociative('SELECT table_number, qualified_at, result_seconds FROM competition_team WHERE id = :id', ['id' => $teamId]),
        );
    }

    /**
     * Whoever edits the event keeps the Results desk
     */
    public function testAnOrganiserPublishesOnTheResultsDeskAsBefore(): void
    {
        $this->addTheManager();
        TestingLogin::asPlayer($this->browser, self::OWNER);

        foreach (['', '/weeks'] as $path) {
            $page = $this->browser->request('GET', self::MANAGE . $path);
            self::assertCount(0, $page->filter('[data-league-night-publish]'));
            self::assertNotEmpty($page->filter('[data-league-results-desk]'));
        }
    }

    /**
     * Of another event of the home's team and of the league's own event alike: a night taken out does not come back by hand
     */
    public function testAddingANightStillNeedsItsEvent(): void
    {
        $this->addTheManager();
        $outside = LeagueFixture::round('a', 'competitive', 5);
        $this->database->executeStatement('DELETE FROM league_week_round WHERE round_id = :id', ['id' => $outside]);
        $this->database->update('competition_round', ['name' => 'A secret draft night'], ['id' => $outside]);

        foreach ([OfficialResultsFixture::ROUND_PAIRS, $outside] as $roundId) {
            $setting = new LeagueWeekRoundSetting($roundId, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE);

            try {
                $this->messageBus->dispatch(new AddRoundsToLeague(self::LEAGUE, [new LeagueRoundToAdd($setting, LeagueFixture::week(1))], self::MANAGER));
                self::fail('LeagueAccessDenied expected');
            } catch (LeagueAccessDenied) {
            }
        }

        // The weeks page offers none and names none, and says who adds them; a night's id changed by hand is refused
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $page = $this->browser->request('GET', self::MANAGE . '/weeks');
        self::assertCount(0, $page->filter('[data-league-week-add], [data-league-add-nights-link]'));
        self::assertStringContainsString('Their nights are added by the organisers of ' . LeagueFixture::SERIES_BROOKFIELD_NAME, $page->filter('[data-league-nights-need-event]')->text());
        self::assertStringNotContainsString('A secret draft night', (string) $this->browser->getResponse()->getContent());

        foreach ([OfficialResultsFixture::ROUND_PAIRS, $outside] as $roundId) {
            /** @var array{weeks: array<int, array{rounds: array<int, array<string, mixed>>}>} $values */
            $values = $page->filter('[data-league-weeks-save]')->form()->getPhpValues();
            $values['weeks'][0]['rounds'][0]['roundId'] = $roundId;
            $this->browser->request('POST', self::MANAGE . '/weeks', $values);
            self::assertResponseStatusCodeSame(422);
            self::assertStringNotContainsString('A secret draft night', (string) $this->browser->getResponse()->getContent());
            self::assertFalse($this->database->fetchOne('SELECT EXISTS (SELECT 1 FROM league_week_round WHERE round_id = :id)', ['id' => $roundId]));
            $this->browser->request('GET', '/en/official-results/rounds/' . $roundId);
            self::assertResponseStatusCodeSame(403);
        }

        // The home's organisers are offered it, as always
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $page = $this->browser->request('GET', self::MANAGE . '/weeks');
        self::assertCount(0, $page->filter('[data-league-nights-need-event]'));
        self::assertStringContainsString('A secret draft night', $page->filter('[data-league-week-add] select')->first()->text());
    }

    /**
     * A night's day and start time are its event's: sent by hand they change nothing, nor does moving the night to another
     * week move a start whose day is not known yet.
     */
    public function testAManagerDoesNotMoveANight(): void
    {
        $this->addTheManager();
        $roundId = LeagueFixture::round('a', 'competitive', 5);
        $this->database->executeStatement('UPDATE competition_round SET day_known = false WHERE id = :id', ['id' => $roundId]);
        $before = $this->database->fetchAssociative('SELECT starts_at, start_time_known, day_known, name FROM competition_round WHERE id = :id', ['id' => $roundId]);
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $page = $this->browser->request('GET', self::MANAGE . '/weeks');
        self::assertCount(0, $page->filter('[data-league-week-round="' . $roundId . '"] select[name$="[week]"]'));

        /** @var array{weeks: array<int, array{rounds?: array<int, array<string, mixed>>}>} $values */
        $values = $page->filter('[data-league-weeks-save]')->form()->getPhpValues();

        foreach ($values['weeks'] as $w => $week) {
            foreach ($week['rounds'] ?? [] as $r => $night) {
                if ($night['roundId'] === $roundId) {
                    $values['weeks'][$w]['rounds'][$r] = [...$night, 'day' => '2030-01-05', 'time' => '09:15', 'week' => '0'];
                }
            }
        }

        $this->browser->request('POST', self::MANAGE . '/weeks', $values);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($before, $this->database->fetchAssociative('SELECT starts_at, start_time_known, day_known, name FROM competition_round WHERE id = :id', ['id' => $roundId]));
        self::assertSame(LeagueFixture::week(1), $this->database->fetchOne('SELECT week_id FROM league_week_round WHERE round_id = :id', ['id' => $roundId]));
    }

    /**
     * The teams page names who plays the league's nights - never the rest of an event's list
     */
    public function testAManagerSeesThePeopleOfTheLeaguesNightsOnly(): void
    {
        $this->addTheManager();
        $this->database->insert('competition_participant', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => LeagueFixture::VENUE_A,
            'name' => 'Quentin Elsewhere',
            'external_id' => LeagueFixture::TICKET_CORNER_CREW,
            'source' => 'manual',
        ]);

        foreach ([self::OWNER => 1, self::MANAGER => 0] as $playerId => $times) {
            TestingLogin::asPlayer($this->browser, $playerId);
            $text = $this->browser->request('GET', self::MANAGE . '/teams')->filter('[data-league-manage]')->text();
            self::assertSame($times, min(1, substr_count($text, 'Quentin Elsewhere')), $playerId);
            // Read as its organiser: a member of a team is named
            $member = $this->database->fetchOne('SELECT name FROM competition_participant WHERE id = :id', ['id' => LeagueFixture::PARTICIPANT_A_CORNER_2]);
            self::assertIsString($member);
            self::assertStringContainsString($member, $text);
        }
    }

    /**
     * "Add somebody" of the live entry: who plays the league's nights at the event - not who is only in its other rounds
     */
    public function testAManagerAddsOnlyPeopleOfTheLeaguesNightsToANight(): void
    {
        $this->addTheManager();
        $outside = LeagueFixture::round('a', 'competitive', 4);
        $this->database->executeStatement('DELETE FROM league_week_round WHERE round_id = :round', ['round' => $outside]);

        $ids = [];

        foreach (['Quentin Elsewhere' => $outside, 'Nora Nowhere' => null, 'Lena Leaguer' => LeagueFixture::round('a', 'relaxed', 1)] as $name => $roundId) {
            $id = $ids[$name] = Uuid::uuid7()->toString();
            $this->database->insert('competition_participant', ['id' => $id, 'competition_id' => LeagueFixture::VENUE_A, 'name' => $name, 'source' => 'manual']);

            if ($roundId !== null) {
                $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $id, 'round_id' => $roundId]);
            }
        }

        /** @var array<string, list<string>> $named */
        $named = [];

        foreach ([self::OWNER, self::MANAGER] as $playerId) {
            TestingLogin::asPlayer($this->browser, $playerId);
            $this->browser->request('GET', '/en/official-results/rounds/' . LeagueFixture::round('a', 'competitive', 5) . '/event-people');
            $people = $this->json()['people'];
            self::assertIsArray($people);
            $named[$playerId] = array_values(array_filter(array_column($people, 'name'), is_string(...)));
        }

        self::assertSame([], array_diff(['Quentin Elsewhere', 'Nora Nowhere', 'Lena Leaguer'], $named[self::OWNER]));
        self::assertContains('Lena Leaguer', $named[self::MANAGER]);
        self::assertNotContains('Quentin Elsewhere', $named[self::MANAGER]);
        self::assertNotContains('Nora Nowhere', $named[self::MANAGER]);

        // Nor does the save take an id the list did not offer: answered like somebody who is not at the event
        $added = [];

        foreach ([self::MANAGER, self::OWNER] as $playerId) {
            TestingLogin::asPlayer($this->browser, $playerId);

            foreach ($ids as $name => $participantId) {
                $teamId = Uuid::uuid7()->toString();
                $this->browser->request('POST', '/en/official-results/rounds/' . LeagueFixture::round('a', 'competitive', 5) . '/changes', server: [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ORIGIN' => 'http://localhost',
                    'HTTP_X_CSRF_TOKEN' => 'csrf-token',
                ], content: json_encode(['dryRun' => $playerId === self::OWNER, 'changes' => [[
                    'clientChangeId' => Uuid::uuid7()->toString(),
                    'entry' => 'team:' . $teamId,
                    'field' => 'result',
                    'from' => null,
                    'to' => ['seconds' => 3000],
                    'newEntry' => ['clientEntryId' => $teamId, 'kind' => 'team', 'name' => null, 'members' => [['participantId' => $participantId]]],
                ]]], JSON_THROW_ON_ERROR));
                $outcomes = $this->json()['outcomes'];
                self::assertIsArray($outcomes);
                self::assertIsArray($outcomes[0]);
                $added[$playerId][$name] = $outcomes[0]['reason'] ?? $outcomes[0]['status'];
            }
        }

        self::assertSame(['Quentin Elsewhere' => 'participant_not_found', 'Nora Nowhere' => 'participant_not_found', 'Lena Leaguer' => 'applied'], $added[self::MANAGER]);
        self::assertSame(['Quentin Elsewhere' => 'applied', 'Nora Nowhere' => 'applied', 'Lena Leaguer' => 'participant_already_in_round'], $added[self::OWNER]);
    }

    /**
     * A night timed online: its hosts decide the results first (OnlineRoundDecided) - on their desk they publish as ever
     */
    public function testAManagerPublishesAnOnlineNightOnlyOnceItIsOverAndDecided(): void
    {
        $roundId = LeagueFixture::round('a', 'competitive', 5);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, $roundId);
        self::assertInstanceOf(CompetitionRound::class, $round);
        $entityManager->persist(new OnlineRound(Uuid::uuid7(), $round, TestClock::now(), null));
        $entityManager->flush();
        // Its day is not over yet at its place
        $starts = fn (\DateTimeImmutable $at): int|string => $this->database->executeStatement('UPDATE competition_round SET starts_at = :at WHERE id = :id', ['id' => $roundId, 'at' => $at->format('Y-m-d H:i:s')]);
        $starts(TestClock::now());
        $this->addTheManager();
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $page = $this->browser->request('GET', self::MANAGE . '/weeks');
        // Said where the button would be - another night of the page still has its token
        $night = $page->filter('[data-league-week-round="' . $roundId . '"]');
        self::assertCount(0, $night->filter('[data-league-night-publish]'));
        self::assertStringContainsString("Timed online - the event's organisers publish it. You can once it is over and decided.", $night->text());
        $token = $page->filter('#league-night-results input[name="_token"]')->attr('value');
        $publish = function () use ($roundId, &$token): string {
            $this->browser->request('POST', self::MANAGE . '/nights/' . $roundId . '/results', ['_token' => $token, 'publish' => '1']);
            self::assertResponseRedirects(self::MANAGE . '/weeks', 303);

            return $this->browser->followRedirect()->text();
        };

        self::assertStringContainsString('This night is timed online and not everything is decided yet.', $publish());
        self::assertFalse($this->isPublished($roundId));

        // An organiser of its event publishes at any time, as on the Results desk
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', self::MANAGE . '/weeks');
        $ownersToken = $this->browser->getCrawler()->filter('#league-night-results input[name="_token"]')->attr('value');
        $this->browser->request('POST', self::MANAGE . '/nights/' . $roundId . '/results', ['_token' => $ownersToken, 'publish' => '1']);
        self::assertResponseRedirects(self::MANAGE . '/weeks', 303);
        self::assertTrue($this->isPublished($roundId));
        $hide = fn (): int|string => $this->database->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => $roundId]);
        $hide();
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $token = $this->browser->request('GET', self::MANAGE . '/weeks')->filter('#league-night-results input[name="_token"]')->attr('value');

        $times = static fn (int $startedAgo, int $stoppedAgo): array => ['started' => TestClock::now()->modify("-{$startedAgo} minutes")->format('Y-m-d H:i:s'), 'stopped' => TestClock::now()->modify("-{$stoppedAgo} minutes")->format('Y-m-d H:i:s'), 'id' => $roundId];
        $end = "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = :started, stopwatch_stopped_at = :stopped WHERE id = :id";

        // Over a minute ago: the players still answer how far they got
        $this->database->executeStatement($end, $times(30, 1));
        $publish();
        self::assertFalse($this->isPublished($roundId));

        $this->database->executeStatement($end, $times(30, 10));
        self::assertCount(1, $this->browser->request('GET', self::MANAGE . '/weeks')->filter('[data-league-week-round="' . $roundId . '"] [data-league-night-publish="publish"]'));
        self::assertStringNotContainsString('not everything is decided yet', $publish());
        self::assertTrue($this->isPublished($roundId));

        // Its clock never started: the results were typed in, nothing more comes once its day is over - a start still planned may
        $hide();
        $this->database->executeStatement('UPDATE competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id', ['id' => $roundId]);
        $publish();
        self::assertFalse($this->isPublished($roundId));
        $starts(TestClock::now()->modify('-3 days'));
        // A night whose day is not known yet is over with its week
        $this->database->executeStatement('UPDATE competition_round SET day_known = false WHERE id = :id', ['id' => $roundId]);
        $publish();
        self::assertFalse($this->isPublished($roundId));
        $this->database->executeStatement("UPDATE competition_round SET day_known = true, stopwatch_status = 'scheduled', stopwatch_started_at = :start WHERE id = :id", ['id' => $roundId, 'start' => TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s')]);
        $publish();
        self::assertFalse($this->isPublished($roundId));
        $this->database->executeStatement('UPDATE competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL WHERE id = :id', ['id' => $roundId]);
        self::assertCount(1, $this->browser->request('GET', self::MANAGE . '/weeks')->filter('[data-league-week-round="' . $roundId . '"] [data-league-night-publish="publish"]'));
        $publish();
        self::assertTrue($this->isPublished($roundId));
    }

    /**
     * A night at somebody else's event that is not public: its day stays, its name does not - the home's own organisers
     * read it, whether they edit the event or not
     */
    public function testAManagerIsNotToldTheNameOfADraftEventElsewhere(): void
    {
        $this->addTheManager();
        $elsewhere = $this->database->fetchOne('SELECT competition_id FROM competition_round WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_PAIRS]);
        self::assertIsString($elsewhere);
        $this->database->executeStatement("UPDATE competition SET is_draft = true, name = 'Hush Hush Masters' WHERE id = :id", ['id' => $elsewhere]);
        $this->database->executeStatement("UPDATE competition_round SET name = 'Whispered final' WHERE id = :id", ['id' => OfficialResultsFixture::ROUND_PAIRS]);
        $this->database->insert('league_week_round', ['id' => Uuid::uuid7()->toString(), 'week_id' => LeagueFixture::week(1), 'round_id' => OfficialResultsFixture::ROUND_PAIRS, 'league_division_id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'make_up' => 0]);

        $this->database->executeStatement('DELETE FROM competition_maintainer WHERE competition_id = :id', ['id' => $elsewhere]);
        $this->database->executeStatement('UPDATE competition SET added_by_player_id = :other, series_id = NULL, organization_id = NULL WHERE id = :id', ['id' => $elsewhere, 'other' => PlayerFixture::PLAYER_PRIVATE]);

        foreach ([self::OWNER => true, self::MANAGER => false] as $playerId => $told) {
            TestingLogin::asPlayer($this->browser, $playerId);

            foreach (['', '/weeks', '/teams', '/divisions', '/puzzles', '/puzzle-plan', '/puzzle-plan/print', '/puzzle-plan/print?part=season', '/puzzle-plan/print?part=cards'] as $path) {
                $page = $this->browser->request('GET', self::MANAGE . $path);
                self::assertResponseIsSuccessful($path);
                $html = (string) $this->browser->getResponse()->getContent();

                if ($told === false) {
                    self::assertStringNotContainsString('Hush Hush Masters', $html, $path);
                    self::assertStringNotContainsString('Whispered final', $html, $path);
                }

                if ($path === '/weeks') {
                    $night = $page->filter('[data-league-week-round="' . OfficialResultsFixture::ROUND_PAIRS . '"]')->text();
                    self::assertStringContainsString($told ? 'Hush Hush Masters' : 'An event that is not public', $night);
                    self::assertStringContainsString("Results are entered by this event's organisers.", $night);
                }
            }
        }
    }

    /**
     * A place and a division are named by people: read as they wrote them on every page, in every question and message
     */
    public function testANightsNameIsEscapedExactlyOnce(): void
    {
        $this->addTheManager();
        $roundId = LeagueFixture::round('a', 'competitive', 5);
        $this->database->executeStatement("UPDATE league_week_round SET place = 'Murphy''s & <b>Co</b>' WHERE round_id = :id", ['id' => $roundId]);
        $this->database->executeStatement("UPDATE league_division SET name = 'Fast & ''Furious''' WHERE id = :id", ['id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE]);
        $name = "Murphy's & <b>Co</b>, Fast & 'Furious', ";

        foreach ([self::OWNER, self::MANAGER] as $playerId) {
            TestingLogin::asPlayer($this->browser, $playerId);

            foreach (['', '/weeks'] as $path) {
                $page = $this->browser->request('GET', self::MANAGE . $path);
                $html = (string) $this->browser->getResponse()->getContent();
                self::assertStringContainsString('Murphy&#039;s &amp; &lt;b&gt;Co', $html);
                self::assertStringNotContainsString('<b>Co', $html, $path);
                self::assertDoesNotMatchRegularExpression('/&amp;(amp|lt|#0*39|quot);/', $html, $path);
                $night = $page->filter(($path === '' ? '#night-' : '[data-league-week-round="') . $roundId . ($path === '' ? '' : '"]'));
                self::assertStringContainsString($name, $night->html() === '' ? '' : $night->text());

                if ($playerId === self::MANAGER) {
                    self::assertStringStartsWith('Publish ' . $name, (string) $night->filter('[data-league-night-publish]')->attr('data-mng-confirm'));
                } elseif ($path === '/weeks') {
                    self::assertStringContainsString($name, (string) $night->filter('[data-league-week-round-remove]')->attr('data-mng-confirm'));
                }
            }
        }

        $token = $this->browser->getCrawler()->filter('#league-night-results input[name="_token"]')->attr('value');

        foreach (['1' => 'Published: ', '0' => 'Not public any more: '] as $publish => $said) {
            $this->browser->request('POST', self::MANAGE . '/nights/' . $roundId . '/results', ['_token' => $token, 'publish' => (string) $publish]);
            self::assertStringContainsString($said . $name, $this->browser->followRedirect()->filter('[data-flash="success"]')->text());
            self::assertStringNotContainsString('<b>Co', (string) $this->browser->getResponse()->getContent());

            if ($publish === 1) {
                self::assertStringStartsWith($name, (string) $this->browser->getCrawler()->filter('[data-league-week-round="' . $roundId . '"] [data-league-night-publish="unpublish"]')->attr('data-mng-confirm-text'));
            }
        }
    }

    /**
     * The publish question says what the Results desk says: who is still missing, entries without a chosen puzzle, an event
     * nobody sees yet, a standing that scores the missing
     */
    public function testThePublishQuestionSaysWhatTheResultsDeskSays(): void
    {
        $this->addTheManager();
        $roundId = LeagueFixture::round('b', 'competitive', 5);
        $this->database->executeStatement('UPDATE competition_team SET result_seconds = NULL, result_pieces_placed = NULL, result_did_not_start = false, result_puzzles = NULL WHERE id = (SELECT id FROM competition_team WHERE round_id = :id ORDER BY id LIMIT 1)', ['id' => $roundId]);
        // Each pair picks one of two puzzles, one pair with a time has not said which
        $this->database->executeStatement("UPDATE competition_round SET puzzle_format = 'pick', puzzles_to_solve = 1 WHERE id = :id", ['id' => $roundId]);
        $this->database->executeStatement('DELETE FROM competition_round_puzzle WHERE round_id = :id', ['id' => $roundId]);

        foreach ([PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02] as $position => $puzzleId) {
            $this->database->insert('competition_round_puzzle', ['id' => Uuid::uuid7()->toString(), 'round_id' => $roundId, 'puzzle_id' => $puzzleId, 'position' => $position + 1, 'hide_until_round_starts' => 0]);
        }

        $this->database->executeStatement("UPDATE competition_team SET result_puzzles = '[{\"roundPuzzleId\": \"x\", \"done\": true}]' WHERE round_id = :id AND result_seconds IS NOT NULL", ['id' => $roundId]);
        $this->database->executeStatement('UPDATE competition_team SET result_puzzles = NULL WHERE id = (SELECT id FROM competition_team WHERE round_id = :id AND result_seconds IS NOT NULL ORDER BY id LIMIT 1)', ['id' => $roundId]);
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $question = fn (): string => (string) $this->browser->request('GET', self::MANAGE . '/weeks')->filter('[data-league-week-round="' . $roundId . '"] [data-league-night-publish="publish"]')->attr('data-mng-confirm-text');
        $intro = '3 of 4 pairs have a result. The others appear on the list as soon as their time is entered. 1 pair has no puzzle chosen. The results, with the names of the pairs and their members, become public. Players with a finished result get one message.';
        self::assertSame($intro, $question());

        // Waiting for approval, then a draft
        $this->database->executeStatement('UPDATE competition SET approved_at = NULL WHERE id = :id', ['id' => LeagueFixture::VENUE_B]);
        $this->database->executeStatement('UPDATE competition_series SET approved_at = NULL WHERE id = :id', ['id' => LeagueFixture::SERIES_BROOKFIELD]);
        self::assertSame($intro . ' This event is not public yet - the results page stays hidden and the players are told once the event is approved.', $question());
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => LeagueFixture::VENUE_B]);
        self::assertStringStartsWith($intro . ' The event is a draft - its results pages stay hidden. ', $question());
        self::assertStringNotContainsString('once the event is approved', $question());

        // A standing the public reads scores the missing pair; one only the organisers see is not told to a manager
        foreach (['Autumn Cup' => TestClock::now()->format('Y-m-d H:i:s'), 'Unseen Cup' => null] as $name => $publishedAt) {
            $this->database->insert('competition_standing', ['id' => Uuid::uuid7()->toString(), 'competition_id' => LeagueFixture::VENUE_B, 'category' => 'duo', 'name' => $name, 'slug' => strtolower(strtr($name, ' ', '-')), 'round_ids' => json_encode([$roundId], JSON_THROW_ON_ERROR), 'created_at' => TestClock::now()->format('Y-m-d H:i:s'), 'missing_rule' => 'as_zero_pieces', 'published_at' => $publishedAt]);
        }

        self::assertStringEndsWith('1 entry without a result will count as a no-show in Autumn Cup.', $question());
    }

    /**
     * A night with two rows of the page stays in the league when one goes: a manager may take that row out
     */
    public function testAManagerRemovesOneOfTwoRowsOfANight(): void
    {
        $this->addTheManager();
        $roundId = LeagueFixture::round('a', 'competitive', 5);
        $this->database->executeStatement('DELETE FROM league_week_round WHERE week_id = :week', ['week' => LeagueFixture::week(1)]);
        $this->database->insert('league_week_round', ['id' => Uuid::uuid7()->toString(), 'week_id' => LeagueFixture::week(1), 'round_id' => $roundId, 'league_division_id' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'make_up' => 0]);
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $page = $this->browser->request('GET', self::MANAGE . '/weeks');
        $removes = $page->filter('[data-league-week-round-remove]');
        self::assertCount(2, $removes);
        self::assertStringContainsString('The night stays in the league with its other line.', (string) $removes->attr('data-mng-confirm-text'));
        // The week that holds nothing else as well, week 5 with its other nights not
        self::assertCount(1, $page->filter('#week-' . LeagueFixture::week(1) . ' [data-league-week-remove]'));
        self::assertCount(0, $page->filter('#week-' . LeagueFixture::week(5) . ' [data-league-week-remove]'));

        $this->browser->submit($page->filter('#week-' . LeagueFixture::week(1) . ' [data-league-week-round-remove]')->form());
        self::assertResponseRedirects(self::MANAGE . '/weeks', 303);
        self::assertSame([LeagueFixture::week(5)], $this->database->fetchFirstColumn('SELECT week_id::text FROM league_week_round WHERE round_id = :id', ['id' => $roundId]));
        self::assertCount(0, $this->browser->followRedirect()->filter('[data-league-week-round-remove]'));
    }

    /**
     * A puzzle still secret is secret to a manager as to everybody: the league's pages and the night's state never name it
     */
    public function testASecretPuzzleIsNotNamedToAManager(): void
    {
        $this->addTheManager();
        $this->database->executeStatement("UPDATE puzzle SET name = 'Whispering Lighthouse' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_5000]);
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $roundId = LeagueFixture::round('a', 'competitive', 5);

        // Not secret: these pages do name it - the home's draft events as well, whose nights are the manager's to work with
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id IN (:a, :b)', ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B]);

        foreach (['/weeks', '/puzzles', '/puzzle-plan'] as $path) {
            self::assertStringContainsString('Whispering Lighthouse', $this->browser->request('GET', self::MANAGE . $path)->text(), $path);
        }

        $this->database->executeStatement('UPDATE puzzle SET hide_until = :until WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_5000, 'until' => TestClock::now()->modify('+1 month')->format('Y-m-d H:i:s')]);

        foreach (['', '/weeks', '/teams', '/divisions', '/puzzles', '/puzzle-plan', '/puzzle-plan/print'] as $path) {
            $this->browser->request('GET', self::MANAGE . $path);
            self::assertResponseIsSuccessful($path);
            self::assertStringNotContainsString('Whispering Lighthouse', (string) $this->browser->getResponse()->getContent(), $path);
        }

        foreach (['/en/official-results/rounds/' . $roundId, '/en/live-results/' . $roundId] as $url) {
            $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringNotContainsString('Whispering Lighthouse', (string) $this->browser->getResponse()->getContent(), $url);
        }
    }

    /**
     * A manager takes no night out of the league that they could not put back: not with a division, a week or the first
     * division, and not one by one. The pages say who can; a request written by hand is refused.
     */
    public function testAManagerTakesNoNightOutOfTheLeague(): void
    {
        $this->addTheManager();
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $nights = $this->nights();
        $refused = function (string $path, array $values) use ($nights): void {
            $this->browser->request('POST', self::MANAGE . $path, $values);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('Only the organisers of ' . LeagueFixture::SERIES_BROOKFIELD_NAME . ' can do that.', (string) $this->browser->getResponse()->getContent());
            self::assertSame($nights, $this->nights());
        };

        // A week with nights, and one night
        $page = $this->browser->request('GET', self::MANAGE . '/weeks');
        self::assertCount(0, $page->filter('[data-league-week-remove], [data-league-week-round-remove]'));
        self::assertGreaterThan(5, $page->filter('[data-league-kept-by-nights]')->count());

        foreach ([['weeks', 0], ['weeks', 0, 'rounds', 0]] as $removed) {
            /** @var array<string, mixed> $values */
            $values = $page->filter('[data-league-weeks-save]')->form()->getPhpValues();
            $at = &$values;

            foreach ($removed as $key) {
                self::assertIsArray($at);
                $at = &$at[$key];
            }

            self::assertIsArray($at);
            $at['remove'] = '1';
            unset($at);
            $refused('/weeks', $values);
        }

        // A division its nights are in
        $page = $this->browser->request('GET', self::MANAGE . '/divisions');
        self::assertCount(0, $page->filter('[data-league-list-form="divisions"] [data-league-list-remove]'));
        self::assertCount(2, $page->filter('[data-league-kept-by-nights]'));
        /** @var array{items: array<int, array<string, string>>} $values */
        $values = $page->filter('[data-league-list-save="divisions"]')->form()->getPhpValues();
        $values['items'][0]['name'] = '';
        $refused('/divisions', $values);
        $refused('/divisions', [...$values, 'confirm_clearing' => '1']);

        // The first division of a league without any: nights at two events, one of them theirs to edit or not, then at one
        $this->database->executeStatement('UPDATE league_week_round SET league_division_id = NULL');
        $this->database->executeStatement('UPDATE league_entrant SET division_id = NULL');
        $this->database->executeStatement('DELETE FROM league_division');

        $edits = fn (string $competitionId): int|string => $this->database->insert('competition_maintainer', ['competition_id' => $competitionId, 'player_id' => self::MANAGER]);

        foreach (['two events', 'two events, one theirs', 'one event'] as $case) {
            match ($case) {
                'two events' => null,
                'two events, one theirs' => $edits(LeagueFixture::VENUE_B),
                'one event' => $this->database->executeStatement('DELETE FROM league_week_round WHERE round_id IN (SELECT id FROM competition_round WHERE competition_id = :id)', ['id' => LeagueFixture::VENUE_B]),
            };
            $nights = $this->nights();
            self::assertGreaterThan(0, $nights);
            $page = $this->browser->request('GET', self::MANAGE . '/divisions');
            self::assertCount(1, $page->filter('[data-league-list-form="divisions"] [data-league-kept-by-nights]'));
            self::assertCount(0, $page->filter('[data-league-list-form="divisions"] input[type="text"]'));
            $values = $page->filter('[data-league-list-save="divisions"]')->form()->getPhpValues();
            $this->browser->request('POST', self::MANAGE . '/divisions', [...$values, 'items' => [['name' => 'Gold']], 'confirm_clearing' => '1']);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($nights, $this->nights());
        }

        // Somebody who edits the event of every night puts them back themselves: asked, then done, as always
        $edits(LeagueFixture::VENUE_A);
        $page = $this->browser->request('GET', self::MANAGE . '/divisions');
        self::assertCount(0, $page->filter('[data-league-kept-by-nights]'));
        $this->browser->request('POST', self::MANAGE . '/divisions', [...$values, 'items' => [['name' => 'Gold']], 'confirm_clearing' => '1']);
        self::assertResponseRedirects(self::MANAGE . '/divisions', 303);
        self::assertSame(0, $this->nights());
        $this->browser->request('GET', self::MANAGE . '/add-nights?competition=' . LeagueFixture::VENUE_A);
        self::assertResponseIsSuccessful();
    }

    /**
     * Who is on which team: a manager says it of people entered in the league's nights, not of the rest of an event's list
     */
    public function testAnAdminOnNoTeamTakesNightsOutAsBefore(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', self::MANAGE . '/weeks');
        self::assertCount(5, $page->filter('[data-league-week-remove]'));
        self::assertCount(0, $page->filter('[data-league-kept-by-nights]'));
        /** @var array{weeks: array<int, array<string, mixed>>} $values */
        $values = $page->filter('[data-league-weeks-save]')->form()->getPhpValues();
        $values['weeks'][0]['remove'] = '1';
        $nights = $this->nights();
        $this->browser->request('POST', self::MANAGE . '/weeks', $values);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($nights - 4, $this->nights());

        $page = $this->browser->request('GET', self::MANAGE . '/divisions');
        self::assertCount(2, $page->filter('[data-league-list-form="divisions"] [data-league-list-remove]'));
        self::assertCount(0, $page->filter('[data-league-kept-by-nights]'));
        /** @var array{items: array<int, array<string, string>>} $values */
        $values = $page->filter('[data-league-list-save="divisions"]')->form()->getPhpValues();
        $values['items'][0]['name'] = '';
        $this->browser->request('POST', self::MANAGE . '/divisions', [...$values, 'confirm_clearing' => '1']);
        self::assertResponseRedirects(self::MANAGE . '/divisions', 303);
        self::assertLessThan($nights - 4, $this->nights());
    }

    public function testAManagerLinksOnlyPeopleOfTheLeaguesNights(): void
    {
        $this->addTheManager();
        $people = [];

        foreach (['Nora Nowhere' => null, 'Lena Leaguer' => LeagueFixture::round('a', 'relaxed', 1)] as $name => $roundId) {
            $people[$name] = Uuid::uuid7()->toString();
            $this->database->insert('competition_participant', ['id' => $people[$name], 'competition_id' => LeagueFixture::VENUE_A, 'name' => $name, 'source' => 'manual']);

            if ($roundId !== null) {
                $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $people[$name], 'round_id' => $roundId]);
            }
        }

        $links = fn (string $name): int => count($this->database->fetchFirstColumn('SELECT id FROM league_entrant_link WHERE participant_id = :id', ['id' => $people[$name]]));

        foreach ([LinkLeagueParticipant::class, UnlinkLeagueParticipant::class] as $message) {
            try {
                $this->messageBus->dispatch(new $message(self::LEAGUE, $people['Nora Nowhere'], LeagueFixture::ENTRANT_CORNER_CREW, actingPlayerId: self::MANAGER));
                self::fail('LeagueLinkRefused expected');
            } catch (LeagueLinkRefused $refused) {
                self::assertSame(LeagueLinkRefused::NOT_IN_LEAGUE, $refused->reason);
                self::assertSame(0, $links('Nora Nowhere'));
            }
        }

        $this->messageBus->dispatch(new LinkLeagueParticipant(self::LEAGUE, $people['Lena Leaguer'], LeagueFixture::ENTRANT_CORNER_CREW, actingPlayerId: self::MANAGER));
        self::assertSame(1, $links('Lena Leaguer'));

        // The home's team knows the whole list
        $this->messageBus->dispatch(new LinkLeagueParticipant(self::LEAGUE, $people['Nora Nowhere'], LeagueFixture::ENTRANT_CORNER_CREW, actingPlayerId: self::OWNER));
        self::assertSame(1, $links('Nora Nowhere'));
    }

    /**
     * The league moves: its managers go along - the new home's team sees them and takes them away, and the nights at the old
     * home's events are not theirs any more
     */
    public function testTheNewHomesTeamSeesAndRemovesTheManagersOfALeagueThatMoved(): void
    {
        $this->addTheManager();
        $night = '/en/official-results/rounds/' . LeagueFixture::round('a', 'competitive', 5);
        TestingLogin::asPlayer($this->browser, self::OWNER);
        self::assertCount(1, $this->browser->request('GET', self::MANAGE . '/settings')->filter('#setting-home-edit [data-league-managers-stay], #setting-home [data-league-managers-stay]'));
        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $this->browser->request('GET', $night);
        self::assertResponseIsSuccessful();

        $this->messageBus->dispatch(new MoveLeagueHome(self::LEAGUE, null, OrganizationFixture::ORGANIZATION_RIVERBEND, PlayerFixture::PLAYER_ADMIN));
        $this->browser->request('GET', $night);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $page = $this->browser->request('GET', self::MANAGE . '/settings');
        self::assertResponseIsSuccessful();
        $this->browser->submit($page->filter('[data-league-manager] form')->form());
        self::assertResponseRedirects(self::MANAGE . '/settings', 303);
        self::assertSame(0, $this->managers());

        TestingLogin::asPlayer($this->browser, self::MANAGER);
        $this->browser->request('GET', self::MANAGE);
        self::assertResponseStatusCodeSame(403);
    }

    private function addTheManager(): void
    {
        self::assertSame(LeagueManagerAddition::Added, $this->messageBus->dispatch(new AddLeagueManager(self::LEAGUE, self::MANAGER, self::OWNER))->last(HandledStamp::class)?->getResult());
        // As between two requests: the rights read before the person was added are of the request that added them
        self::getContainer()->get('services_resetter')->reset();
    }

    private function nights(): int
    {
        return count($this->database->fetchFirstColumn('SELECT id FROM league_week_round'));
    }

    private function managers(): int
    {
        return count($this->database->fetchFirstColumn('SELECT id FROM league_manager'));
    }

    private function isPublished(string $roundId): bool
    {
        return $this->database->fetchOne('SELECT results_published_at IS NOT NULL FROM competition_round WHERE id = :id', ['id' => $roundId]) === true;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        /** @var array<string, mixed> $json */
        return $json;
    }
}
