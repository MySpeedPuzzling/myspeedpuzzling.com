<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionStandingsLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan\PuzzlePlanSeason;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mercure\Update;

/**
 * "Who sees the plan" on the plan's page and "Your puzzle" on the league's page (docs/features/leagues/puzzle-plan.md "Who
 * sees the plan"): the organiser's row and its save, the block for a team's own player - and that nothing anybody else is
 * given ever holds the puzzle or says that there is a plan. When which puzzle shows: LeagueTeamPuzzlesTest.
 */
final class LeagueYourPuzzleTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string OTHER_TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string RIVAL = PlayerFixture::PLAYER_PRIVATE;
    // On no night of the league, so that nothing but the plan can name it
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_01;
    private const string PAGE = '/en/leagues/lantern-street-puzzle-league';

    private KernelBrowser $browser;
    private Connection $database;
    private PuzzlePlanSeason $season;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lyp_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-your-puzzle-test')));
        $this->database = self::getContainer()->get(Connection::class);
        // The first night began an hour ago
        $this->season = PuzzlePlanSeason::create(self::getContainer()->get(EntityManagerInterface::class), self::ORGANISER, new DateTimeImmutable('2026-10-14 11:00:00'), 2, ['Monday' => ['teams' => ['Amber Owls', 'Birch Street']]], [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02]);
        $this->database->executeStatement("UPDATE competition_participant SET player_id = :player, connected_via = 'organiser' WHERE name = 'Amber Owls Two'", ['player' => self::PLAYER]);
        $this->database->executeStatement("UPDATE competition_participant SET player_id = :player, connected_via = 'organiser' WHERE name = 'Birch Street One'", ['player' => self::OTHER_TEAM]);
        $this->database->executeStatement("INSERT INTO league_puzzle_set_item (id, league_id, puzzle_id, copies, position) VALUES (gen_uuid_v7(), :league, :puzzle, 3, 1)", ['league' => $this->season->leagueId, 'puzzle' => self::PUZZLE]);
        $this->database->executeStatement('INSERT INTO league_planned_puzzle (id, league_id, entrant_id, round_id, puzzle_id, by_hand) VALUES (gen_uuid_v7(), :league, :team, :night, :puzzle, false)', [
            'league' => $this->season->leagueId,
            'team' => $this->season->teams['Amber Owls'],
            'night' => $this->season->rounds['Monday'][1],
            'puzzle' => self::PUZZLE,
        ]);
    }

    public function testTheOrganiserChoosesWhoSeesThePlanAndReadsWhatTheTeamsSeeNow(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', $this->planUrl());
        self::assertSame('organisers', $crawler->filter('[data-league-plan-visibility]')->attr('data-league-plan-visibility'), 'the default, for a league from before the setting too');
        self::assertStringContainsString('Only organisers', $this->row($crawler));
        self::assertStringContainsString('Teams see nothing of it now.', $this->row($crawler));
        self::assertSame(['organisers', 'night_start', 'before_night'], $crawler->filter('input[name="plan_visibility"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));

        $crawler = $this->save('night_start');
        self::assertSame('plan-visibility', $crawler->filter('[data-organizer-landing-target-value]')->attr('data-organizer-landing-target-value'));
        self::assertStringContainsString('Right now 1 of 2 teams sees its puzzle.', $this->row($crawler));

        $this->database->executeStatement('UPDATE league SET published_at = NULL WHERE id = :league', ['league' => $this->season->leagueId]);
        self::assertStringContainsString('the league\'s page is not public', $this->row($this->browser->request('GET', $this->planUrl())));
        // The organisers' preview shows what the public will see - no block, also when they play themselves
        $this->database->executeStatement("UPDATE competition_participant SET player_id = :player, connected_via = 'organiser' WHERE name = 'Amber Owls One'", ['player' => self::ORGANISER]);
        $this->browser->request('GET', self::PAGE);
        self::assertSelectorExists('[data-league-preview-banner]');
        self::assertSelectorNotExists('[data-league-your-puzzle]');

        // Not a choice of the page, no token, not the organiser
        $token = $this->token();
        $this->browser->request('POST', $this->planUrl() . '/who-sees-it', ['_token' => $token, 'plan_visibility' => 'everybody']);
        self::assertResponseStatusCodeSame(422);
        $this->browser->request('POST', $this->planUrl() . '/who-sees-it', ['plan_visibility' => 'organisers']);
        self::assertResponseStatusCodeSame(403);
        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $this->browser->request('POST', $this->planUrl() . '/who-sees-it', ['_token' => $token, 'plan_visibility' => 'before_night']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('night_start', $this->database->fetchOne('SELECT plan_visibility FROM league WHERE id = :league', ['league' => $this->season->leagueId]));
    }

    public function testOnlyTheTeamsOwnPlayerIsGivenThePuzzle(): void
    {
        $this->open('night_start');
        // A guest first: the shared render is made before the player comes, and read again after
        $this->assertNothingOfThePlan('a guest, before');

        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $crawler = $this->browser->request('GET', self::PAGE);
        $block = $crawler->filter('[data-league-your-puzzle]');
        self::assertCount(1, $block);
        self::assertStringContainsString('Week 1 Wed 14 Oct, 06:00', $block->filter('.puzzle-row-more-facts')->text());
        self::assertSame('Amber Owls', trim($block->filter('[data-league-your-puzzle-team]')->text()));
        self::assertStringContainsString(self::PUZZLE, (string) $block->filter('a.puzzle-row-name')->attr('href'));
        self::assertStringNotContainsString('Amber Owls Two', $block->text());
        self::assertCount(0, $crawler->filter('turbo-frame [data-league-your-puzzle]'), 'never in the table part, which guests share and the live swap brings');
        $cacheControl = (string) $this->browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);

        // The live push says only that the league changed - no puzzle, no team, no setting
        self::getContainer()->get(LeagueLiveUpdates::class)->changed($this->season->leagueId);
        self::getContainer()->get(AfterResponse::class)->run();
        self::assertSame(['{"type":"' . CompetitionStandingsLiveUpdates::TYPE . '"}'], array_map(static fn (Update $update): string => $update->getData(), $this->hub()->getPublishedUpdates()));

        // Not even for the player: what an open page fetches, the JSON, the embed
        foreach ($this->sharedUrls() as $url) {
            $this->assertSaysNothing($url, 'the player');
        }

        // API v1 with the player's own token
        $this->browser->restart();
        PatTestHelper::addBearerToken($this->browser, PatTestHelper::createToken($this->browser, self::PLAYER));
        $this->assertSaysNothing('/api/v1/leagues/' . $this->season->leagueId, 'the player\'s token');

        foreach (['another team' => self::OTHER_TEAM, 'no team' => PlayerFixture::PLAYER_PRIVATE, 'an admin' => PlayerFixture::PLAYER_ADMIN] as $who => $playerId) {
            $this->browser->restart();
            TestingLogin::asPlayer($this->browser, $playerId);
            $this->assertNothingOfThePlan($who);
        }

        $this->browser->restart();
        $this->assertNothingOfThePlan('a guest, after');

        // A rival who picked an unlinked name of the team from the event's list
        $this->database->executeStatement("UPDATE competition_participant SET player_id = :player, connected_via = 'claim' WHERE name = 'Amber Owls One'", ['player' => self::RIVAL]);
        TestingLogin::asPlayer($this->browser, self::RIVAL);
        $this->assertNothingOfThePlan('a rival who picked a name');
    }

    public function testANightWhoseDayIsNotKnownYetSaysItsWeek(): void
    {
        $this->open('before_night');
        $this->database->executeStatement('UPDATE competition_round SET day_known = false WHERE id = :night', ['night' => $this->season->rounds['Monday'][1]]);

        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $block = $this->browser->request('GET', self::PAGE)->filter('[data-league-your-puzzle]');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Week of', $block->text());
        self::assertStringNotContainsString('Wed', $block->text(), 'never the first day of the week as if it were the day');
    }

    public function testThePageAsksForThePlanOnlyWhenItIsOpenToTheTeams(): void
    {
        $measure = function (): int {
            $this->startCountingQueries($this->browser);
            $this->browser->request('GET', self::PAGE);
            self::assertResponseIsSuccessful();

            return $this->queryCount($this->browser);
        };
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $measure();
        $closed = $measure();
        $this->open('before_night');
        self::assertSame($closed + 1, $measure(), 'a player of no team: who is on which team');

        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $measure();
        $opened = $measure();
        self::assertSelectorExists('[data-league-your-puzzle]');
        $this->open('organisers');
        self::assertSame($opened - 5, $measure(), 'a team\'s player: + the league, the plan, the entries, their own times on these puzzles for the card');

        $this->browser->restart();
        $measure();
        $warm = $measure();
        $this->open('before_night');
        self::assertSame(1, $warm);
        self::assertSame(1, $measure(), 'a guest: never');
    }

    private function assertNothingOfThePlan(string $who): void
    {
        foreach ([self::PAGE, ...$this->sharedUrls()] as $url) {
            $this->assertSaysNothing($url, $who);
        }
    }

    private function assertSaysNothing(string $url, string $who): void
    {
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        // "Your puzzles" is a group of the menu Me on every page
        $content = str_replace('<h2 class="desk-menu-head">Your puzzles</h2>', '', (string) $this->browser->getResponse()->getContent());
        self::assertStringContainsString('Amber Owls', $content, 'No canary: the league is not there: ' . $url);
        $name = $this->database->fetchOne('SELECT name FROM puzzle WHERE id = :puzzle', ['puzzle' => self::PUZZLE]);
        self::assertIsString($name);

        foreach ([$name, self::PUZZLE, 'your-puzzle', 'Your puzzle', 'night_start', 'lanVisibility', 'plan_visibility'] as $sign) {
            self::assertStringNotContainsString($sign, $content, $who . ': ' . $url);
        }
    }

    /**
     * @return list<string>
     */
    private function sharedUrls(): array
    {
        $id = $this->season->leagueId;

        return ['/en/league-table/' . $id, '/api/leagues/' . $id, '/embed/league/' . $id];
    }

    private function open(string $visibility): void
    {
        $this->database->executeStatement('UPDATE league SET plan_visibility = :visibility WHERE id = :league', ['visibility' => $visibility, 'league' => $this->season->leagueId]);
    }

    private function save(string $visibility): Crawler
    {
        $form = $this->browser->request('GET', $this->planUrl())->filter('[data-league-plan-visibility] button[type="submit"]')->form();
        $form->setValues(['plan_visibility' => $visibility]);
        $this->browser->submit($form);
        self::assertResponseRedirects($this->planUrl(), 303);
        self::assertSame([], $this->hub()->getPublishedUpdates(), 'Open pages of the league are told that something about its plan changed.');

        return $this->browser->followRedirect();
    }

    private function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }

    private function token(): string
    {
        return (string) $this->browser->request('GET', $this->planUrl())->filter('[data-league-plan-visibility] input[name="_token"]')->attr('value');
    }

    private function row(Crawler $crawler): string
    {
        return $crawler->filter('#plan-visibility .mng-row-main')->text();
    }

    private function planUrl(): string
    {
        return '/en/manage-league/' . $this->season->leagueId . '/puzzle-plan';
    }
}
