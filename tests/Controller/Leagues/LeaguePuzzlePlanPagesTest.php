<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan\PuzzlePlanSeason;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The organiser's puzzle plan (docs/features/leagues/puzzle-plan.md "The page"): the first click, the plan and its
 * picker, what does not fit, the print page, who may see it - and that nothing of it is told to anybody else. The plan's
 * rules themselves: LeaguePuzzlePlanHandlersTest, LeaguePuzzlePlannerTest.
 */
final class LeaguePuzzlePlanPagesTest extends WebTestCase
{
    private const array PUZZLES = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03];

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
    }

    public function testOneClickMakesThePlanAndAPlaceIsChangedByHand(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street', 'Cloudberry']]], onEveryNight: false);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', $this->url($season));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        // Before the first plan: the nights' puzzles with 3 copies each, and one button
        self::assertCount(0, $crawler->filter('[data-league-plan-grid]'));
        self::assertSame(['3', '3', '3'], $crawler->filter('[data-league-plan-sets-form] input[name^="copies[league]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));

        $form = $crawler->filter('[data-league-plan-make]')->form();
        $form->setValues(array_fill_keys(array_map(static fn (string $id): string => sprintf('copies[league][%s]', $id), self::PUZZLES), '1'));
        $this->browser->submit($form);
        self::assertResponseRedirects($this->url($season), 303);
        $crawler = $this->browser->followRedirect();

        self::assertSame('fine', $crawler->filter('[data-league-plan-status]')->attr('data-league-plan-status'));
        self::assertCount(9, $crawler->filter('[data-league-plan-cell="upcoming"]'));
        self::assertSame(array_fill(0, 9, '1/1'), $crawler->filter('[data-league-plan-counts] .lpp-count')->each(static fn (Crawler $count): string => $count->text()));

        foreach ($crawler->filter('[data-league-plan-team]') as $row) {
            self::assertCount(3, array_unique(new Crawler($row)->filter('[data-league-plan-cell]')->each(static fn (Crawler $cell): string => (string) $cell->attr('data-letter'))));
        }

        // Nights 2 and 3 have no puzzles yet: offered, done by one click, and gone from the page
        self::assertCount(1, $crawler->filter('[data-league-plan-nights]'));
        $this->browser->submit($crawler->filter('[data-league-plan-add-to-nights]')->form());
        self::assertResponseRedirects($this->url($season), 303);
        $crawler = $this->browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-league-plan-nights]'));

        // Another puzzle by hand: what it collides with is marked and said, and it is saved
        $place = $crawler->filter(sprintf('[data-team="%s"]', $season->teams['Amber Owls']))->first();
        $other = $crawler->filter(sprintf('[data-team="%s"]', $season->teams['Amber Owls']))->eq(1);
        $key = self::PUZZLES[ord((string) $other->attr('data-letter')) - ord('A')];
        $this->post($season, 'place', ['team' => (string) $place->attr('data-team'), 'night' => (string) $place->attr('data-night'), 'puzzle' => $key]);
        self::assertResponseRedirects($this->url($season), 303);
        $crawler = $this->browser->followRedirect();

        self::assertSame('conflict', $crawler->filter('[data-league-plan-status]')->attr('data-league-plan-status'));
        self::assertSame(['repeat', 'over_copies'], $crawler->filter('[data-league-plan-issue]')->each(static fn (Crawler $issue): string => (string) $issue->attr('data-league-plan-issue')));
        self::assertCount(3, $crawler->filter('[data-league-plan-conflict]'));
        self::assertStringContainsString('but you have 1 copy', $crawler->filter('[data-league-plan-issue="over_copies"]')->text());
        self::assertStringNotContainsString('%', $crawler->filter('[data-league-plan-status]')->text());

        // Shuffle with the hand-picked places makes everything fit again
        $this->post($season, 'make', ['shuffle' => '1', 'also_by_hand' => '1']);
        self::assertSame('fine', $this->browser->followRedirect()->filter('[data-league-plan-status]')->attr('data-league-plan-status'));

        // On paper: a page per night with all three teams, or the season
        $crawler = $this->browser->request('GET', $this->url($season) . '/print');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('[data-league-plan-print="night"]'));
        self::assertCount(9, $crawler->filter('.row .letter'));
        self::assertCount(1, $this->browser->request('GET', $this->url($season) . '/print?week=' . $season->weeks[2])->filter('[data-league-plan-print="night"]'));
        self::assertCount(9, $this->browser->request('GET', $this->url($season) . '/print?part=season')->filter('.season td'));

        // Cards for the boxes: one per team and night, US Letter in English, the day in words with its weekday
        $crawler = $this->browser->request('GET', $this->url($season) . '/print?part=cards');
        self::assertResponseIsSuccessful();
        $cards = $crawler->filter('[data-league-plan-card]');
        self::assertCount(9, $cards);
        self::assertCount(2, $crawler->filter('[data-league-plan-print="cards"]'), '8 cards to a page.');
        self::assertCount(2, $crawler->filter('[data-league-plan-print="cards"].paper-letter'));
        // The night starts at midnight UTC: the evening before at the venue
        self::assertSame('Mon, 19 Oct', $crawler->filter('[data-league-plan-card-when]')->first()->text());
        // One place: no place on the cards; on a phone each group of choices is a row of buttons
        self::assertCount(3, $crawler->filter('[data-league-plan-card-choices] .choice-group'));
        $nightLetters = array_chunk($crawler->filter('[data-league-plan-card] .letter')->each(static fn (Crawler $letter): string => $letter->text()), 3);
        self::assertSame(array_fill(0, 3, ['A', 'B', 'C']), $nightLetters, 'By puzzle, night by night.');
        $byTeam = $this->browser->request('GET', $this->url($season) . '/print?part=cards&order=team&paper=a4');
        self::assertSame(['Amber Owls', 'Birch Street', 'Cloudberry'], array_slice($byTeam->filter('[data-league-plan-card] .card-team')->each(static fn (Crawler $team): string => $team->text()), 0, 3));
        self::assertCount(2, $byTeam->filter('[data-league-plan-print="cards"].paper-a4'));
        // Other languages: A4 and their own words
        $czech = $this->browser->request('GET', '/sprava-ligy/' . $season->leagueId . '/plan-puzzli/tisk?part=cards');
        self::assertCount(2, $czech->filter('[data-league-plan-print="cards"].paper-a4'));
        self::assertSame('po 19. 10.', $czech->filter('[data-league-plan-card-when]')->first()->text());
        // Cards of more than one place say where: the night's place, else its event
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE league_week_round SET place = :place WHERE week_id = :week',
            ['place' => 'Harbour Hall', 'week' => $season->weeks[1]],
        );
        $placed = $this->browser->request('GET', $this->url($season) . '/print?part=cards&all=1')->filter('[data-league-plan-card-when]');
        self::assertSame('Mon, 19 Oct · Harbour Hall', $placed->first()->text());
        self::assertStringEndsWith(' · Monday', $placed->last()->text());
    }

    public function testEachDivisionHasItsOwnCopiesAndWhatDoesNotFitIsSaidInWords(): void
    {
        $season = $this->season([
            'Long tables' => ['teams' => ['Amber Owls', 'Birch Street', 'Cloudberry'], 'division' => 'Competitive', 'puzzles' => [self::PUZZLES[0], self::PUZZLES[1]]],
            'Short tables' => ['teams' => ['Driftwood'], 'division' => 'Relaxed', 'puzzles' => [self::PUZZLES[2]]],
        ], weeks: 2);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', $this->url($season));
        self::assertSame('divisions', $crawler->filter('input[name="mode"][checked]')->attr('value'));

        $competitive = $season->divisions['Competitive'];
        $relaxed = $season->divisions['Relaxed'];
        $this->post($season, 'sets', ['mode' => 'divisions', 'plan' => '1', 'copies' => [
            $competitive => [self::PUZZLES[0] => '1', self::PUZZLES[1] => '1'],
            // A puzzle the page never offered is left out
            $relaxed => [self::PUZZLES[2] => '1', PuzzleFixture::PUZZLE_9000 => '5'],
        ]]);
        self::assertResponseRedirects($this->url($season), 303);
        $crawler = $this->browser->followRedirect();

        self::assertCount(2, $crawler->filter('[data-league-plan-block]'));
        $issues = $crawler->filter('[data-league-plan-issue]')->each(static fn (Crawler $issue): string => $issue->text());
        self::assertContains('Week 1, Week 2 · Competitive: 3 teams, but only 2 puzzles on the tables. One team has none.', $issues);
        self::assertContains('Relaxed: 2 nights, but only 1 puzzle - each team has one night without a new puzzle', $issues);

        // Nothing chosen: said on the page, nothing saved
        $this->post($season, 'sets', ['mode' => 'divisions', 'copies' => [$competitive => [self::PUZZLES[0] => '0']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-league-plan-error]');
        self::assertSame(3, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM league_puzzle_set_item WHERE league_id = :league', ['league' => $season->leagueId]));
    }

    public function testADivisionWithoutPuzzlesIsToldTheTwoWaysOnAndFillCountsWhatItCanPlace(): void
    {
        $season = $this->season([
            'Long tables' => ['teams' => ['Amber Owls', 'Birch Street'], 'division' => 'Competitive'],
            'Short tables' => ['teams' => ['Driftwood'], 'division' => 'Relaxed', 'puzzles' => []],
        ], weeks: 2);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $said = 'Relaxed has no puzzles yet - use one set for the whole league, or add puzzles to its nights.';
        $crawler = $this->browser->request('GET', $this->url($season));
        self::assertStringContainsString($said, $crawler->filter('[data-league-plan-no-puzzles]')->text());

        $competitive = $season->divisions['Competitive'];
        $this->post($season, 'sets', ['mode' => 'divisions', 'plan' => '1', 'copies' => [$competitive => [self::PUZZLES[0] => '3', self::PUZZLES[1] => '3']]]);
        $crawler = $this->browser->followRedirect();
        $issue = $crawler->filter('[data-league-plan-issue]');
        self::assertSame(['no_puzzles'], $issue->each(static fn (Crawler $issue): string => (string) $issue->attr('data-league-plan-issue')));
        self::assertStringContainsString($said, $issue->text());
        self::assertCount(1, $issue->filter('[data-league-plan-one-set]'));
        self::assertCount(0, $crawler->filter('[data-league-plan-fill]'), 'nothing to press while nobody can be placed');

        // One set for everybody: the places of Relaxed wait for the button, no line calls it a problem
        $this->post($season, 'sets', ['mode' => 'league', 'copies' => ['league' => [self::PUZZLES[0] => '3', self::PUZZLES[1] => '3']]]);
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('2 places can be filled now', $crawler->filter('[data-league-plan-status]')->text());
        self::assertSame('Fill 2 empty places', trim($crawler->filter('[data-league-plan-fill]')->text()));
        self::assertCount(0, $crawler->filter('[data-league-plan-issue]'));
    }

    public function testAPlayedPlaceIsAFactAndOnlyTheOrganiserSeesThePlan(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street']]], firstNight: new DateTimeImmutable('2026-10-06 00:00:00'));
        $season->record('Amber Owls', 1, self::PUZZLES[2], RoundEntryResult::finished(3600));
        $url = $this->url($season);

        // Nobody but the league's organisers, whatever they send
        $this->browser->request('GET', $url);
        self::assertResponseRedirects();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach ([$url, $url . '/print'] as $page) {
            $this->browser->request('GET', $page);
            self::assertResponseStatusCodeSame(403, $page);
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', $url);
        $this->browser->submit($crawler->filter('[data-league-plan-make]')->form());
        $crawler = $this->browser->followRedirect();
        $played = $crawler->filter('[data-league-plan-cell="played"]');
        self::assertSame(['C'], $played->each(static fn (Crawler $cell): string => (string) $cell->attr('data-letter')));
        self::assertSame('span', $played->nodeName(), 'A recorded puzzle is not a button.');

        $this->post($season, 'place', ['team' => $season->teams['Amber Owls'], 'night' => $season->rounds['Monday'][1], 'puzzle' => self::PUZZLES[0]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('already has a result', $this->browser->getCrawler()->filter('[data-league-plan-error]')->text());

        // Without the page's token nothing happens
        $this->browser->request('POST', $url . '/make', ['shuffle' => '1']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testASecretPuzzleIsALetterOnThePageAndOnPaper(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street']]]);
        $database = self::getContainer()->get(Connection::class);
        $secret = self::PUZZLES[1];
        $database->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hides_everywhere = true, hide_mode = 'entirely' WHERE puzzle_id = :puzzle AND round_id IN (:one, :two, :three)",
            ['puzzle' => $secret, 'one' => $season->rounds['Monday'][1], 'two' => $season->rounds['Monday'][2], 'three' => $season->rounds['Monday'][3]],
        );
        $database->executeStatement("UPDATE puzzle SET hide_until = '2026-11-21', hide_image_until = '2026-11-21' WHERE id = :puzzle", ['puzzle' => $secret]);
        $name = $database->fetchOne('SELECT name FROM puzzle WHERE id = :puzzle', ['puzzle' => $secret]);
        self::assertIsString($name);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', $this->url($season));
        $this->browser->submit($crawler->filter('[data-league-plan-make]')->form());
        self::assertResponseRedirects();

        foreach (['', '/print', '/print?part=season', '/print?part=cards'] as $page) {
            $this->browser->request('GET', $this->url($season) . $page);
            $content = (string) $this->browser->getResponse()->getContent();
            self::assertResponseIsSuccessful();
            // A box card names it by its letter alone: "B" + "still secret"
            self::assertStringContainsString($page === '/print?part=cards' ? 'still secret' : 'Puzzle B (still secret)', $content, $page);
            self::assertStringNotContainsString($name, $content, $page);
            self::assertStringNotContainsString($secret, $content, $page);
        }
    }

    public function testANightThatCannotTakeASecretPuzzleSaysWhichNightKeepsItAndUntilWhen(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street', 'Cloudberry Crew']]], onEveryNight: false);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hides_everywhere = false, hide_mode = 'entirely' WHERE puzzle_id = :puzzle AND round_id = :round",
            ['puzzle' => self::PUZZLES[1], 'round' => $season->rounds['Monday'][1]],
        );
        $name = $database->fetchOne('SELECT name FROM puzzle WHERE id = :puzzle', ['puzzle' => self::PUZZLES[1]]);
        self::assertIsString($name);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->submit($this->browser->request('GET', $this->url($season))->filter('[data-league-plan-make]')->form());

        $this->post($season, 'nights', []);
        self::assertResponseStatusCodeSame(422);
        $error = $this->browser->getCrawler()->filter('[data-league-plan-error]')->text();
        self::assertStringContainsString('“B” is still secret on “Week 1 (Monday)” until', $error);
        self::assertStringContainsString('October 2026', $error);
        self::assertStringContainsString('Reveal it there first, or wait until then.', $error);
        self::assertStringNotContainsString($name, (string) $this->browser->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $values
     */
    private function post(PuzzlePlanSeason $season, string $action, array $values): void
    {
        $token = $this->browser->request('GET', $this->url($season))->filter('form:not([data-league-publish]) input[name="_token"]')->first()->attr('value');
        $this->browser->request('POST', $this->url($season) . '/' . $action, ['_token' => $token, ...$values]);
    }

    private function url(PuzzlePlanSeason $season): string
    {
        return '/en/manage-league/' . $season->leagueId . '/puzzle-plan';
    }

    /**
     * @param array<string, array{teams: list<string>, day?: int, division?: string, side?: string, puzzles?: list<string>}> $evenings
     */
    private function season(array $evenings, int $weeks = 3, bool $onEveryNight = true, null|DateTimeImmutable $firstNight = null): PuzzlePlanSeason
    {
        return PuzzlePlanSeason::create(
            self::getContainer()->get('doctrine.orm.entity_manager'),
            PlayerFixture::PLAYER_WITH_STRIPE,
            $firstNight ?? new DateTimeImmutable('2026-10-20 00:00:00'),
            $weeks,
            $evenings,
            self::PUZZLES,
            $onEveryNight,
        );
    }
}
