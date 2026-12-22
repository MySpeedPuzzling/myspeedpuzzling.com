<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Message\AddLeagueManager;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Message\RemoveLeagueManager;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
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
        $page = $this->browser->request('GET', self::MANAGE . '/settings');
        self::assertCount(0, $page->filter('[data-league-manager]'));

        // Nobody chosen, somebody new, then the same again with somebody of the team
        foreach (['' => 'Choose somebody to add first.', self::MANAGER => 'Added as a manager.', self::MANAGER . ',' . self::OWNER => 'Already a manager - nothing changed.'] as $players => $told) {
            $form = $page->filter('[data-league-managers-add] form')->form();
            $form['add_league_managers_form[players]'] = (string) $players;
            $this->browser->submit($form);
            self::assertResponseRedirects(self::MANAGE . '/settings', 303);
            $page = $this->browser->followRedirect();
            self::assertStringContainsString($told, $page->text());
        }

        self::assertStringContainsString('Already in the team and can manage the league anyway - not added.', $page->text());
        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->database->fetchFirstColumn('SELECT player_id FROM league_manager WHERE league_id = :id', ['id' => self::LEAGUE]));
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $page->filter('[data-league-manager]')->text());
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $this->browser->request('GET', self::MANAGE)->filter('[data-league-managed-by-line]')->text());

        $page = $this->browser->request('GET', self::MANAGE . '/settings');
        $this->browser->submit($page->filter('[data-league-manager] form')->form());
        self::assertResponseRedirects(self::MANAGE . '/settings', 303);
        self::assertSame(0, $this->managers());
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
        self::assertCount(1, $page->filter('[data-league-list-item="' . self::LEAGUE . '"]'));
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
        self::assertSame(['playerId' => self::MANAGER, 'organiser' => false], $state['viewer']);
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
        $token = $page->filter('#league-night-results input[name="_token"]')->attr('value');
        $this->browser->request('POST', (string) $button->attr('formaction'), ['_token' => $token, 'publish' => '1', 'return' => self::MANAGE . '/weeks']);
        self::assertResponseRedirects(self::MANAGE . '/weeks', 303);
        self::assertTrue($this->isPublished($roundId));

        $page = $this->browser->request('GET', self::MANAGE . '/weeks');
        $button = $page->filter('[data-league-week-round="' . $roundId . '"] [data-league-night-publish="unpublish"]')->first();
        $this->browser->request('POST', (string) $button->attr('formaction'), ['_token' => $token, 'publish' => '0']);
        self::assertResponseStatusCodeSame(303);
        self::assertFalse($this->isPublished($roundId));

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
        self::assertCount(1, $page->filter('[data-league-nights-need-event]'));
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

        // The home's team is offered it, as always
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
            'source' => 'organizer',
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

    private function addTheManager(): void
    {
        self::assertSame(LeagueManagerAddition::Added, $this->messageBus->dispatch(new AddLeagueManager(self::LEAGUE, self::MANAGER, self::OWNER))->last(HandledStamp::class)?->getResult());
        // As between two requests: the rights read before the person was added are of the request that added them
        self::getContainer()->get('services_resetter')->reset();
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
