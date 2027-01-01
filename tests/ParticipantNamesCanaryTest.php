<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\DeclaredAdvancementStep;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\PublishedStanding;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as F;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineGiveaways\OnlineGiveawaysScene;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;

/**
 * Names in public results (docs/features/competitions-management/participant-names-privacy.md): once an event shortens
 * names, every public page of it shows "Gina Q." and never the last name the organiser typed - organiser pages keep the
 * full names. The read side has no chokepoint (every public reader builds its rows itself), so **add every new public
 * surface that lists an event's participants here.**
 *
 * OfficialResultsFixture: "Results Cup" ended 10 days ago; Anna Fast is linked to the public "Admin User", Hugo Slow to
 * the public "John Doe", Gina Quick to the private "Jane Smith".
 */
final class ParticipantNamesCanaryTest extends WebTestCase
{
    use WithRankingData;

    use AnalyticsStudioTesting;

    /** Every last name of the fixture's participants - none may show on a public page once names are shortened */
    private const array FULL_NAMES = ['Anna Fast', 'Ben Steady', 'Cara Tied', 'Dan Unfinished', 'Eva Noshow', 'Filip Pending', 'Gina Quick', 'Hugo Slow', 'Ivan Last', 'Ben Sharp'];

    public function testWithoutTheSettingEveryPageShowsTheFullNamesAsBefore(): void
    {
        $browser = self::createClient();

        $content = $this->get($browser, '/en/events/results-cup/results/group-a');
        self::assertStringContainsString('Anna Fast', $content);
        self::assertStringNotContainsString('Anna F.', $content);
        // A linked player's profile name only joins a shortened name
        self::assertStringNotContainsString('data-profile-name', $content);
    }

    public function testAfterTheEventEveryPublicSurfaceShowsShortenedNames(): void
    {
        $browser = self::createClient();
        $database = $this->shortenAfterTheEvent();
        $database->executeStatement(
            'UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:b, :pairs)',
            ['b' => F::ROUND_GROUP_B, 'pairs' => F::ROUND_PAIRS],
        );
        $database->executeStatement('UPDATE competition SET competitor_pages = true WHERE id = :id', ['id' => F::COMPETITION_RESULTS_CUP]);
        PublishedStanding::insert($database, F::COMPETITION_RESULTS_CUP, 'overall-solo', 'Overall solo', 'solo', [F::ROUND_GROUP_A, F::ROUND_GROUP_B]);
        $token = $this->addDisplay($database);

        $surfaces = [
            // The round pages: solo with linked profiles, a pair's members
            '/en/events/results-cup/results/group-a' => ['Anna F.', 'Ben St.'],
            '/en/events/results-cup/results/group-b' => ['Gina Q.', 'Hugo S.'],
            '/en/events/results-cup/results/pairs' => ['Cara T.', 'Dan U.'],
            // Who's going on the event page: "Ben Sharp" has no entry, so only the list tells the two Bens apart
            '/en/events/results-cup' => ['Ben Sh.', 'Ben St.'],
            '/en/competitor/' . F::COMPETITION_RESULTS_CUP => ['Gina Q.', 'Ivan L.'],
            '/en/competitor/' . F::COMPETITION_RESULTS_CUP . '/p/' . F::PARTICIPANT_BEN => ['Ben St.'],
            '/en/events/results-cup/standings/overall-solo' => ['Anna F.', 'Gina Q.'],
            '/analytics-studio/' . F::ROUND_GROUP_B . '/state' => ['Gina Q.'],
            '/display/' . $token . '/state' => ['Gina Q.', 'Hugo S.'],
            '/display/' . $token => ['Gina Q.'],
        ];

        // A guest and a signed-in stranger (PLAYER_REGULAR blocks Gina - her rows are rightly gone for him)
        foreach ([null, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $this->clearAnalyticsStudioCache();

            // Anna's own list names her partner - signed in only
            $ofViewer = $viewer !== null ? ['/en/your-official-times/' . F::COMPETITION_RESULTS_CUP => ['Ben St.']] : [];

            foreach ([...$surfaces, ...$ofViewer] as $url => $shortNames) {
                $content = html_entity_decode($this->get($browser, $url), ENT_QUOTES | ENT_HTML5);

                foreach ($shortNames as $shortName) {
                    self::assertStringContainsString($shortName, $content, "No canary: {$url} does not show {$shortName}.");
                }

                foreach (self::FULL_NAMES as $fullName) {
                    self::assertStringNotContainsString($fullName, $content, "{$url} shows the full name {$fullName}.");
                }

                // The private player's profile name never joins her shortened name - nor names her on the who's-going list
                self::assertStringNotContainsString('Jane Smith', $content, $url);
            }
        }
    }

    public function testALinkedPublicProfileAddsItsNameToTheShortenedName(): void
    {
        $browser = self::createClient();
        $database = $this->shortenAfterTheEvent();
        $database->executeStatement(
            'UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :b',
            ['b' => F::ROUND_GROUP_B],
        );

        $content = $this->get($browser, '/en/events/results-cup/results/group-b');
        self::assertStringContainsString('Hugo S.', $content);
        self::assertStringContainsString('(John Doe)', $content);
        self::assertStringContainsString('Gina Q.', $content);
        self::assertStringNotContainsString('Jane Smith', $content);

        // The private player's allowed friend sees her profile, as everywhere else
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $content = $this->get($browser, '/en/events/results-cup/results/group-b');
        self::assertStringContainsString('Gina Q.', $content);
        self::assertStringContainsString('(Jane Smith)', $content);
    }

    public function testBeforeTheEventEndsNamesStayFull(): void
    {
        $browser = self::createClient();
        $database = $this->shortenAfterTheEvent();
        // The event moves to the day after tomorrow - it has not ended
        $database->executeStatement(
            'UPDATE competition SET date_from = ' . TestClock::SQL_NOW . " + INTERVAL '2 days', date_to = " . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id",
            ['id' => F::COMPETITION_RESULTS_CUP],
        );

        $content = $this->get($browser, '/en/events/results-cup/results/group-a');
        self::assertStringContainsString('Anna Fast', $content);
        self::assertStringNotContainsString('Anna F.', $content);
    }

    public function testAlwaysShortensBeforeTheEventToo(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "UPDATE competition SET participant_names = 'always', date_from = " . TestClock::SQL_NOW . " + INTERVAL '2 days', date_to = " . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id",
            ['id' => F::COMPETITION_RESULTS_CUP],
        );

        $content = $this->get($browser, '/en/events/results-cup/results/group-a');
        self::assertStringContainsString('Anna F.', $content);
        self::assertStringNotContainsString('Anna Fast', $content);
    }

    public function testOrganiserPagesKeepTheFullNames(): void
    {
        $browser = self::createClient();
        $this->shortenAfterTheEvent();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $content = $this->get($browser, '/en/participants-sheet-api/' . F::COMPETITION_RESULTS_CUP . '/state');
        self::assertStringContainsString('Gina Quick', $content);
        self::assertStringContainsString('Anna Fast', $content);
    }

    /**
     * The public league (leagues PUB): a team's people of an event that shortens names. LeagueFixture: "Ivy Brook" is a
     * participant of Tea & Tiles.
     */
    public function testThePublicLeagueShowsShortenedNames(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('pn_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/participant-names-canary')));
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition SET participant_names = 'always' WHERE id IN (SELECT competition_id FROM competition_participant WHERE name = 'Ivy Brook')",
        );

        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
            $content = $this->get($browser, $url);
            self::assertStringContainsString('Ivy B.', $content, 'No canary: ' . $url);
            self::assertStringNotContainsString('Ivy Brook', $content, $url);
        }
    }

    /**
     * Names the organisers hid (hidden-names.md): whatever the event's setting is, "Hidden Puzzler" stands in place of the name on
     * every public surface, with nothing of the profile behind it - for a guest and for somebody signed in alike.
     */
    #[TestWith([null])]
    #[TestWith(['always'])]
    public function testAHiddenPersonIsNamedOnNoPublicSurface(null|string $shown): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:b, :pairs)',
            ['b' => F::ROUND_GROUP_B, 'pairs' => F::ROUND_PAIRS],
        );
        $database->executeStatement('UPDATE competition SET competitor_pages = true, participant_names = :shown WHERE id = :id', ['id' => F::COMPETITION_RESULTS_CUP, 'shown' => $shown]);
        $standing = PublishedStanding::insert($database, F::COMPETITION_RESULTS_CUP, 'overall-solo', 'Overall solo', 'solo', [F::ROUND_GROUP_A, F::ROUND_GROUP_B]);
        DeclaredAdvancementStep::insert($database, F::COMPETITION_RESULTS_CUP, [F::ROUND_GROUP_A, F::ROUND_GROUP_B], [F::ROUND_FINAL], qualifyCount: 2);
        // Linked to a public profile, linked to nobody, and a team called by a hidden member's name
        $database->executeStatement(
            'UPDATE competition_participant SET name_hidden_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:anna, :hugo, :ivan, :cara)',
            ['anna' => F::PARTICIPANT_ANNA, 'hugo' => F::PARTICIPANT_HUGO, 'ivan' => F::PARTICIPANT_IVAN, 'cara' => F::PARTICIPANT_CARA],
        );
        $database->executeStatement("UPDATE competition_team SET name = 'Team of Cara Tied' WHERE id = :id", ['id' => F::TEAM_CORNERS]);
        $token = $this->addDisplay($database);
        $gina = $shown === null ? 'Gina Quick' : 'Gina Q.';

        $surfaces = [
            '/en/events/results-cup/results/group-a' => 'Hidden Puzzler',
            '/en/events/results-cup/results/group-b' => 'Hidden Puzzler',
            '/en/events/results-cup/results/pairs' => 'Hidden Puzzler',
            '/en/events/results-cup' => 'Hidden Puzzler',
            '/eventy/results-cup' => 'Utajený Puzzler',
            '/en/competitor/' . F::COMPETITION_RESULTS_CUP => 'Hidden Puzzler',
            '/en/competitor/' . F::COMPETITION_RESULTS_CUP . '/p/' . F::PARTICIPANT_IVAN => 'Hidden Puzzler',
            '/en/competitor/' . F::COMPETITION_RESULTS_CUP . '/p/' . F::PARTICIPANT_HUGO => 'Hidden Puzzler',
            '/en/events/results-cup/standings/overall-solo' => 'Hidden Puzzler',
            '/embed/standing/' . $standing => 'Hidden Puzzler',
            '/api/competition-standings/' . $standing => 'Hidden Puzzler',
            '/en/events/results-cup/bracket' => 'Hidden Puzzler',
            '/analytics-studio/' . F::ROUND_GROUP_B . '/state' => 'Hidden Puzzler',
            '/display/' . $token . '/state' => 'Hidden Puzzler',
            '/display/' . $token => 'Hidden Puzzler',
        ];

        // A guest, somebody else, and the person themself (their own page names their profile, never the event's name)
        foreach ([null, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->restart();
            $own = $viewer === PlayerFixture::PLAYER_REGULAR ? ['John Doe', PlayerFixture::PLAYER_REGULAR] : [];
            // The names one may join under: signed in only, and without the hidden ones
            $ofViewer = $viewer === PlayerFixture::PLAYER_WITH_FAVORITES ? ['/en/join-event/' . F::COMPETITION_RESULTS_CUP => $shown === null ? 'Ben Steady' : 'Ben S.'] : [];
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $this->clearAnalyticsStudioCache();

            foreach ($surfaces + $ofViewer as $url => $inPlace) {
                $content = html_entity_decode($this->get($browser, $url), ENT_QUOTES | ENT_HTML5);
                self::assertStringContainsString($inPlace, $content, "No canary: {$url} does not show a hidden person.");

                // Their names whole or shortened, and the profiles behind two of them: by name, address and code
                foreach (array_diff(['Anna Fast', 'Anna F.', 'Hugo Slow', 'Hugo S.', 'Ivan Last', 'Ivan L.', 'Cara Tied', 'Cara T.', 'John Doe', 'Admin User', PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN], $own) as $gone) {
                    self::assertStringNotContainsString($gone, $content, "{$url} gives a hidden person away: {$gone}.");
                }
            }

            // Everybody else as before
            self::assertStringContainsString($viewer === PlayerFixture::PLAYER_REGULAR ? 'Dan U' : $gina, $this->get($browser, '/en/events/results-cup/results/' . ($viewer === PlayerFixture::PLAYER_REGULAR ? 'pairs' : 'group-b')));
        }

        // The organisers go on seeing who it is, marked
        $browser->restart();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $sheet = $this->get($browser, '/en/participants-sheet-api/' . F::COMPETITION_RESULTS_CUP . '/state');
        self::assertStringContainsString('Ivan Last', $sheet);
        self::assertSame(4, substr_count($sheet, '"nameHidden":"yes"'));
    }

    public function testAHiddenPersonIsNamedInNoLeagueRankingOrGiveaway(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('hn_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/participant-names-canary')));
        $data = $this->rankingData();
        $data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $ranking = $data->ranking();
        $rankingPage = $data->published($ranking);
        OnlineGiveawaysScene::seed($data->database);
        $data->database->executeStatement(
            'UPDATE competition_participant SET name_hidden_at = ' . TestClock::SQL_NOW . " WHERE name IN ('Ivy Brook', 'Robin Vale') OR competition_id = :online",
            ['online' => OnlineGiveawaysScene::COMPETITION],
        );

        $surfaces = [
            '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG => 'Ivy Brook',
            '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS => 'Ivy Brook',
            '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS => 'Ivy Brook',
            $rankingPage => 'Robin',
            '/api/leagues/' . $ranking => 'Robin',
            '/embed/league/' . $ranking => 'Robin',
            OnlineGiveawaysScene::EVENT_PAGE => 'Olivia',
            OnlineGiveawaysScene::RESULTS_PAGE => 'Olivia',
        ];

        foreach ($surfaces as $url => $gone) {
            $content = html_entity_decode($this->get($browser, $url), ENT_QUOTES | ENT_HTML5);
            self::assertStringContainsString('Hidden Puzzler', $content, 'No canary: ' . $url);
            self::assertStringNotContainsString($gone, $content, $url);
        }

        self::assertStringContainsString('Kim Marsh', $this->get($browser, $rankingPage));
    }

    /**
     * Hidden in the sheet = gone from answers that were cached a moment before, and back at once when shown again.
     */
    public function testHidingANameReachesCachedStandingsLeaguesAndRankingsAtOnce(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('hc_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/participant-names-canary')));
        $database = self::getContainer()->get(Connection::class);
        $data = $this->rankingData();
        $data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800, 'Kim Marsh' => 1900]);
        $ranking = $data->ranking();
        $rankingPage = $data->published($ranking);
        $standing = PublishedStanding::insert($database, F::COMPETITION_RESULTS_CUP, 'overall-solo', 'Overall solo', 'solo', [F::ROUND_GROUP_A]);

        $cases = [
            'Ben Steady' => ['/en/events/results-cup/standings/overall-solo', '/embed/standing/' . $standing, '/api/competition-standings/' . $standing],
            'Ivy Brook' => ['/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS],
            'Robin Vale' => [$rankingPage, '/api/leagues/' . $ranking, '/embed/league/' . $ranking],
        ];
        // An admin edits every event
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        foreach ($cases as $name => $urls) {
            $row = $database->fetchAssociative('SELECT id, competition_id FROM competition_participant WHERE name = ? ORDER BY id LIMIT 1', [$name]);
            self::assertIsArray($row);
            $seen = array_filter($urls, fn (string $url): bool => str_contains($this->get($browser, $url), $name));
            self::assertSame($urls, $seen, 'Not cached with the name before it is hidden.');

            $this->setNameHidden($browser, $row, null, 'yes');
            foreach ($urls as $url) {
                self::assertStringNotContainsString($name, $this->get($browser, $url), "{$url} still shows a name hidden a moment ago.");
            }

            $this->setNameHidden($browser, $row, 'yes', null);
            foreach ($urls as $url) {
                self::assertStringContainsString($name, $this->get($browser, $url), "{$url} does not show the name again.");
            }
        }
    }

    /**
     * @param array<string, mixed> $participant
     */
    private function setNameHidden(KernelBrowser $browser, array $participant, null|string $from, null|string $to): void
    {
        self::assertIsString($participant['competition_id']);
        $browser->request('POST', '/en/participants-sheet-api/' . $participant['competition_id'] . '/changes', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode([
            'changesetId' => Uuid::uuid7()->toString(),
            'dryRun' => false,
            'groups' => [['id' => 'g', 'changes' => [['op' => 'field', 'participant' => $participant['id'], 'field' => 'nameHidden', 'from' => $from, 'to' => $to]]]],
        ], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"applied"', (string) $browser->getResponse()->getContent());
    }

    private function shortenAfterTheEvent(): Connection
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "UPDATE competition SET participant_names = 'after_event' WHERE id = :id",
            ['id' => F::COMPETITION_RESULTS_CUP],
        );
        // A second Ben whose last name starts with the same letter - the two are told apart by more letters
        $database->executeStatement(
            "INSERT INTO competition_participant (id, competition_id, name, country, source) VALUES (:id, :competition, 'Ben Sharp', 'cz', 'manual')",
            ['id' => Uuid::uuid7()->toString(), 'competition' => F::COMPETITION_RESULTS_CUP],
        );

        return $database;
    }

    private function addDisplay(Connection $database): string
    {
        $token = 'DispNames111111111111a';
        $database->insert('competition_display', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => F::COMPETITION_RESULTS_CUP,
            'kind' => 'screen',
            'name' => 'Hall',
            'token' => $token,
            'locale' => 'en',
            'design' => '{"schema": 1, "elements": [{"id": "board001", "type": "leaderboard", "hidden": false, "when": {"phases": ["idle"]}, "props": {"rows": 10, "source": "live"}}]}',
            'created_at' => TestClock::FROZEN_NOW,
            'updated_at' => TestClock::FROZEN_NOW,
            'follow_mode' => 'pinned',
            'pinned_round_id' => F::ROUND_GROUP_B,
            'uses_results' => true,
            'uses_live_results' => true,
        ], ['uses_results' => 'boolean', 'uses_live_results' => 'boolean']);

        return $token;
    }

    private function get(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }

    /**
     * A ranking over time (leagues/ranking.md): a person with a line of an event that shortens names is shortened.
     */
    public function testARankingOverTimeShowsShortenedNames(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $data = $this->rankingData();
        $event = $data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $data->event('Summer', '2026-06-06 10:00:00', ['Kim Marsh' => 1800]);
        $data->database->executeStatement("UPDATE competition SET participant_names = 'always' WHERE id = :id", ['id' => $event['event']]);
        $ranking = $data->ranking();
        $page = $data->published($ranking);
        $lines = (string) $browser->request('GET', $page)->filter('[data-ranking-rows] li:contains("Robin") turbo-frame')->attr('src');

        foreach ([$page, $lines, '/api/leagues/' . $ranking, '/embed/league/' . $ranking] as $url) {
            $content = $this->get($browser, $url);
            self::assertStringContainsString('Robin V.', $content, 'No canary: ' . $url);
            self::assertStringNotContainsString('Robin Vale', $content, $url);
        }
    }

    /**
     * Giveaways of an online event (venue-parts.md §6): the winners' names in the public "Giveaways" section of the event
     * page and the round results page follow the event's setting
     */
    public function testTheGiveawayWinnersShowShortenedNames(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        OnlineGiveawaysScene::seed($database);
        $database->executeStatement("UPDATE competition SET participant_names = 'always' WHERE id = :id", ['id' => OnlineGiveawaysScene::COMPETITION]);

        foreach ([OnlineGiveawaysScene::EVENT_PAGE, OnlineGiveawaysScene::RESULTS_PAGE] as $page) {
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            $section = $crawler->filter('[data-online-giveaways]');
            self::assertCount(1, $section, "{$page}: no giveaways section - it is no canary");
            self::assertStringContainsString('Olivia O.', $section->text(), $page);
            self::assertStringNotContainsString('Online', str_replace('Online Test Cup', '', $section->text()), "{$page}: the last name shows");
        }
    }
}
