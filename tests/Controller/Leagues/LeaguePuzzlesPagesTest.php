<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\RoundPuzzlesVisibleNow;
use SpeedPuzzling\Web\Results\VisibleRoundPuzzle;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * "Puzzles this season" (league-division-puzzles) on LeagueFixture's pairs league: the public block per division with
 * its fastest teams, the organiser's puzzles page and its save, the overview's notice, and "Enter times" next to each
 * night the organiser may edit. Week 2 Competitive = PUZZLE_6000 at both venues (published: Corner Crew 3420, Quick
 * Corners 3450, Blue Border 3610, Piece Keepers 3700, Sky Pieces 3900); week 5 Competitive = a pick 1 of 3 round on
 * PUZZLE_5000, PUZZLE_6000 and PUZZLE_1000_05 at both venues, recorded but not published.
 */
final class LeaguePuzzlesPagesTest extends WebTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PAGE = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;
    private const string FRAGMENT = '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS;
    private const string MANAGE = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS;
    private const string PUZZLES = self::MANAGE . '/puzzles';
    private const string COMPETITIVE = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
    private const string RELAXED = LeagueFixture::LEAGUE_DIVISION_RELAXED;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // The guests' render is cached per generation: one kernel and a pool of this test's own
        $this->browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lgp_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-puzzles-test')));
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEachDivisionShowsItsPuzzlesWithTheFastestTeams(): void
    {
        foreach ([self::PAGE, self::FRAGMENT] as $url) {
            $crawler = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful();

            // Competitive: week 2's puzzle first, then week 5's pool in the round's order (by name - no position set)
            self::assertSame([PuzzleFixture::PUZZLE_6000, ...$this->byName([PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_1000_05])], self::puzzleIds($crawler, 0), $url);
            // Relaxed's nights have no puzzle: no block at all
            self::assertCount(0, self::panel($crawler, 1)->filter('[data-league-puzzles]'), $url);

            // Week 2 is published: the three fastest of 5 teams; week 5's times are not published - none under its puzzles
            self::assertSame([['1', 'Corner Crew', '57:00'], ['2', 'Quick Corners', '57:30'], ['3', 'Blue Border', '1:00:10']], self::topRows($crawler, PuzzleFixture::PUZZLE_6000), $url);
            self::assertSame([], self::topRows($crawler, PuzzleFixture::PUZZLE_5000), $url);
            self::assertSame([], self::topRows($crawler, PuzzleFixture::PUZZLE_1000_05), $url);

            // Picture and name link the puzzle page and open the puzzle's card; no team id is printed
            self::assertCount(2, $crawler->filter(sprintf('[data-league-puzzle="%s"] a[data-opens-puzzle-card][href*="%s"]', PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_6000)));
            self::assertStringNotContainsString(LeagueFixture::ENTRANT_CORNER_CREW, (string) $this->browser->getResponse()->getContent());
        }

        // The embed leaves the block out
        $this->browser->request('GET', '/embed/league/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('data-league-puzzles', (string) $this->browser->getResponse()->getContent());
    }

    /** The site's facts of a puzzle in a list, the same for everybody - none beside a picture that is kept back */
    public function testAPuzzleSaysItsUsualTimeAndHowOftenItWasSolved(): void
    {
        $this->database->executeStatement('INSERT INTO puzzle_statistics (puzzle_id, solved_times_count, fastest_time_solo, median_time_solo) VALUES (:id, 1240, 3600, 5400)', ['id' => PuzzleFixture::PUZZLE_6000]);
        $facts = fn (): Crawler => $this->browser->request('GET', self::PAGE)->filter(sprintf('[data-league-puzzle="%s"] .puzzle-row-facts', PuzzleFixture::PUZZLE_6000));

        $shown = $facts();
        self::assertCount(1, $shown->filter('.puzzle-row-fact-usual'));
        self::assertSame('1240×', $shown->filter('.puzzle-solved-times > span[aria-hidden]')->text());

        $this->database->executeStatement('UPDATE puzzle SET hide_image_until = :until WHERE id = :id', ['until' => '2099-01-01 00:00:00', 'id' => PuzzleFixture::PUZZLE_6000]);
        $this->changed();
        $kept = $facts();
        self::assertCount(1, $kept);
        self::assertCount(0, $kept->filter('.puzzle-row-fact'));
    }

    public function testTopTimesTieFinishedOnlyOneRowPerTeamAndTheSwitch(): void
    {
        // Quick Corners equal Corner Crew's 3420 (the place is shared); Blue Border's week 5 night (3590 on the same
        // puzzle) is published - its better time is its one row; Piece Keepers' week 2 turns unfinished - not a time
        $this->database->executeStatement('UPDATE competition_team SET result_seconds = 3420 WHERE round_id = :round AND result_seconds = 3450', ['round' => LeagueFixture::round('b', 'competitive', 2)]);
        $this->database->executeStatement('UPDATE competition_team SET result_seconds = NULL, result_pieces_placed = 1500 WHERE round_id = :round AND result_seconds = 3700', ['round' => LeagueFixture::round('b', 'competitive', 2)]);
        $this->database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ', results_first_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :round', ['round' => LeagueFixture::round('b', 'competitive', 5)]);

        $crawler = $this->browser->request('GET', self::PAGE);
        $rows = self::topRows($crawler, PuzzleFixture::PUZZLE_6000);
        self::assertSame(['1', '1', '3'], array_column($rows, 0));
        self::assertEqualsCanonicalizing(['Corner Crew', 'Quick Corners'], [$rows[0][1], $rows[1][1]]);
        self::assertSame(['3', 'Blue Border', '59:50'], $rows[2]);
        // Week 5 at venue B is published now: its 5000 and 1000-piece times show
        self::assertSame([['1', 'Quick Corners', '56:00']], self::topRows($crawler, PuzzleFixture::PUZZLE_5000));
        self::assertSame([['1', 'Corner Crew', '55:00'], ['2', 'Piece Keepers', '1:00:40']], self::topRows($crawler, PuzzleFixture::PUZZLE_1000_05));

        // Switched off: the puzzles stay, their times go
        $this->database->executeStatement('UPDATE league SET puzzle_top_times = false WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $this->changed();
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(3, self::panel($crawler, 0)->filter('[data-league-puzzle]'));
        self::assertCount(0, $crawler->filter('[data-league-puzzle-top]'));
    }

    public function testASharedNightsPuzzleGoesToADivisionOnlyWithAPublishedResult(): void
    {
        // Week 5's rotation night is shared by both divisions at both venues
        $this->shareWeekFive();

        $crawler = $this->browser->request('GET', self::PAGE);
        // Publicly nobody has a published time on 5000 / 1000 yet: neither division shows them (6000 is week 2's)
        self::assertSame([PuzzleFixture::PUZZLE_6000], self::puzzleIds($crawler, 0));
        self::assertCount(0, self::panel($crawler, 1)->filter('[data-league-puzzles]'));

        // The organiser reads the recorded results: Competitive by results, Relaxed not shown, nothing to assign
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', self::PUZZLES);
        self::assertResponseIsSuccessful();
        self::assertSame('shown', self::automatic($crawler, PuzzleFixture::PUZZLE_5000, self::COMPETITIVE));
        self::assertSame('not_shown', self::automatic($crawler, PuzzleFixture::PUZZLE_5000, self::RELAXED));
        self::assertCount(0, $crawler->filter('[data-league-puzzle-not-assigned]'));

        // Published: Competitive shows them publicly, Relaxed still not
        $this->browser->restart();
        $this->database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ', results_first_published_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:a, :b)', ['a' => LeagueFixture::round('a', 'competitive', 5), 'b' => LeagueFixture::round('b', 'competitive', 5)]);
        $this->changed();
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertEqualsCanonicalizing([PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_1000_05], self::puzzleIds($crawler, 0));
        self::assertCount(0, self::panel($crawler, 1)->filter('[data-league-puzzles]'));
    }

    public function testAPuzzleNobodyPlayedOnASharedNightIsNotAssignedYet(): void
    {
        $this->shareWeekFive();
        $extra = $this->addRoundPuzzle(LeagueFixture::round('a', 'competitive', 5), PuzzleFixture::PUZZLE_500_01);

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', self::PUZZLES);
        self::assertCount(1, $crawler->filter(sprintf('[data-league-puzzle-row="%s"] [data-league-puzzle-not-assigned]', PuzzleFixture::PUZZLE_500_01)));
        self::assertSame('not_assigned', self::automatic($crawler, PuzzleFixture::PUZZLE_500_01, self::COMPETITIVE));
        self::assertSame('not_assigned', self::automatic($crawler, PuzzleFixture::PUZZLE_500_01, self::RELAXED));
        self::assertCount(1, $crawler->filter('[data-league-puzzles-not-assigned]'));

        // The overview names it among the warnings, with the way to the puzzles page
        $crawler = $this->browser->request('GET', self::MANAGE);
        self::assertCount(1, $crawler->filter('[data-league-warning="puzzles_not_assigned"] a[href$="/puzzles"]'));

        // Publicly in no division
        $this->browser->restart();
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertNotContains(PuzzleFixture::PUZZLE_500_01, [...self::puzzleIds($crawler, 0), ...self::puzzleIds($crawler, 1)]);
        self::assertNotSame('', $extra);

        // Kept out on purpose ("Not shown" in one division, nothing else): decided - no badge, no warning
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', self::PUZZLES);
        $form = $crawler->filter('[data-league-puzzles-form]')->form();
        $form['choices[' . self::COMPETITIVE . '][' . PuzzleFixture::PUZZLE_500_01 . ']'] = 'not_shown';
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PUZZLES, 303);
        $crawler = $this->browser->request('GET', self::PUZZLES);
        self::assertCount(0, $crawler->filter('[data-league-puzzle-not-assigned]'));
        self::assertCount(0, $crawler->filter('[data-league-puzzles-not-assigned]'));
        self::assertSame('not_shown', self::automatic($crawler, PuzzleFixture::PUZZLE_500_01, self::RELAXED));
        $crawler = $this->browser->request('GET', self::MANAGE);
        self::assertCount(0, $crawler->filter('[data-league-warning="puzzles_not_assigned"]'));
    }

    public function testASharedNightIsOneLineWithOneEnterTimes(): void
    {
        $this->shareWeekFive();
        // A row written again moves behind the others in the table: the divisions keep the league's order all the same
        $this->database->executeStatement('UPDATE league_week_round SET make_up = make_up WHERE round_id = :round AND league_division_id <> :relaxed', ['round' => LeagueFixture::round('a', 'competitive', 5), 'relaxed' => self::RELAXED]);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $crawler = $this->browser->request('GET', self::MANAGE);
        $night = $crawler->filter(sprintf('[data-league-nights] [data-league-night="%s"]', LeagueFixture::round('a', 'competitive', 5)));
        self::assertCount(1, $night);
        self::assertCount(1, $night->filter('[data-league-enter-times]'));
        // What is seen: the buttons' hidden names say the night in full, its divisions too
        $hidden = $night->filter('.visually-hidden')->each(static fn (Crawler $name): string => $name->text());
        self::assertStringContainsString('Competitive + Relaxed', implode(' ', $hidden));
        $text = str_replace($hidden, '', (string) preg_replace('/\s+/', ' ', $night->text()));
        // Each division once (the round's own name may already carry one of them)
        self::assertSame(1, substr_count(strtolower($text), 'competitive'), $text);
        self::assertSame(1, substr_count(strtolower($text), 'relaxed'), $text);

        $crawler = $this->browser->request('GET', self::MANAGE . '/weeks');
        self::assertCount(1, $crawler->filter(sprintf('[data-league-enter-times="%s"]', LeagueFixture::round('a', 'competitive', 5))));
        $night = $crawler->filter(sprintf('[data-league-week-round="%s"]', LeagueFixture::round('a', 'competitive', 5)));
        self::assertCount(1, $night, 'one row on the weeks page too');
        self::assertCount(2, $night->filter('input[name$="[divisionIds][]"][checked]'));
    }

    public function testTheOrganisersChoicesWinAndTheSwitchSaves(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', self::PUZZLES);
        self::assertResponseIsSuccessful();
        self::assertSame('shown', self::automatic($crawler, PuzzleFixture::PUZZLE_6000, self::COMPETITIVE));
        self::assertSame('not_shown', self::automatic($crawler, PuzzleFixture::PUZZLE_6000, self::RELAXED));

        $form = $crawler->filter('[data-league-puzzles-form]')->form();
        $form['choices[' . self::RELAXED . '][' . PuzzleFixture::PUZZLE_6000 . ']'] = 'shown';
        $form['choices[' . self::COMPETITIVE . '][' . PuzzleFixture::PUZZLE_5000 . ']'] = 'not_shown';
        $switch = $form['show_top_times'];
        self::assertInstanceOf(ChoiceFormField::class, $switch);
        $switch->untick();
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PUZZLES, 303);

        self::assertSame(
            [[self::COMPETITIVE, PuzzleFixture::PUZZLE_5000, false], [self::RELAXED, PuzzleFixture::PUZZLE_6000, true]],
            array_map(
                static fn (array $row): array => [self::text($row['league_division_id']), self::text($row['puzzle_id']), (bool) $row['shown']],
                $this->database->fetchAllAssociative('SELECT league_division_id, puzzle_id, shown FROM league_division_puzzle WHERE league_id = :id ORDER BY shown, puzzle_id', ['id' => LeagueFixture::LEAGUE_PAIRS]),
            ),
        );
        self::assertFalse((bool) $this->database->fetchOne('SELECT puzzle_top_times FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));

        $crawler = $this->browser->request('GET', self::PUZZLES);
        self::assertSame('shown', $crawler->filter(sprintf('[data-league-puzzle-row="%s"] [data-league-puzzle-choice="%s"] option[selected]', PuzzleFixture::PUZZLE_6000, self::RELAXED))->attr('value'));

        // Publicly: Relaxed shows 6000, Competitive no longer 5000, no times
        $this->browser->restart();
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertSame([PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_1000_05], self::puzzleIds($crawler, 0));
        self::assertSame([PuzzleFixture::PUZZLE_6000], self::puzzleIds($crawler, 1));
        self::assertCount(0, $crawler->filter('[data-league-puzzle-top]'));

        // Back to automatic clears the choice
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', self::PUZZLES);
        $form = $crawler->filter('[data-league-puzzles-form]')->form();
        $form['choices[' . self::RELAXED . '][' . PuzzleFixture::PUZZLE_6000 . ']'] = 'auto';
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PUZZLES, 303);
        self::assertSame('1', self::text($this->database->fetchOne('SELECT COUNT(*) FROM league_division_puzzle WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS])));
    }

    public function testOnlyTheLeaguesEditorsOpenThePuzzlesPage(): void
    {
        $this->browser->request('GET', self::PUZZLES);
        self::assertResponseRedirects();

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', self::PUZZLES);
        self::assertResponseStatusCodeSame(403);

        // A bad token changes nothing
        $this->browser->restart();
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $this->browser->request('POST', self::PUZZLES, ['_token' => 'nope', 'show_top_times' => '0']);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue((bool) $this->database->fetchOne('SELECT puzzle_top_times FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
    }

    public function testASecretPuzzleIsLeftOutUntilItsRevealAndAKeptPictureIsNotShown(): void
    {
        // 1000-piece: secret with a manual reveal not made yet (entirely); 5000: its picture only
        $this->database->executeStatement("UPDATE competition_round_puzzle SET hide_until_round_starts = true, reveal_mode = 'manual', hide_mode = 'entirely' WHERE round_id IN (:a, :b) AND puzzle_id = :puzzle", ['a' => LeagueFixture::round('a', 'competitive', 5), 'b' => LeagueFixture::round('b', 'competitive', 5), 'puzzle' => PuzzleFixture::PUZZLE_1000_05]);
        $this->database->executeStatement("UPDATE competition_round_puzzle SET hide_until_round_starts = true, reveal_mode = 'manual', hide_mode = 'image_only' WHERE round_id = :a AND puzzle_id = :puzzle", ['a' => LeagueFixture::round('a', 'competitive', 5), 'puzzle' => PuzzleFixture::PUZZLE_5000]);

        // The event pages' rule says the same
        $visible = self::getContainer()->get(RoundPuzzlesVisibleNow::class)->forRound(LeagueFixture::round('a', 'competitive', 5), TestClock::now());
        self::assertSame([PuzzleFixture::PUZZLE_5000 => true, PuzzleFixture::PUZZLE_6000 => false], array_column(array_map(static fn (VisibleRoundPuzzle $puzzle): array => [$puzzle->puzzleId, $puzzle->imageHidden], $visible->puzzles), 1, 0));

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertSame([PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_5000], self::puzzleIds($crawler, 0));
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_1000_05, $content);
        // The kept picture: the name without a link to the puzzle page, no image
        $card = $crawler->filter(sprintf('[data-league-puzzle="%s"]', PuzzleFixture::PUZZLE_5000));
        self::assertCount(0, $card->filter('a'));
        self::assertCount(0, $card->filter('img'));

        // Not even the event's organiser is shown it before the reveal (every surface showing a round's puzzles)
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', self::PUZZLES);
        self::assertCount(0, $crawler->filter(sprintf('[data-league-puzzle-row="%s"]', PuzzleFixture::PUZZLE_1000_05)));
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_1000_05, (string) $this->browser->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{list<string>, int, int}> setup, week 5 puzzles shown, of them without a picture
     */
    public static function hidingRules(): iterable
    {
        $a5 = "'" . LeagueFixture::round('a', 'competitive', 5) . "'";
        $secret = static fn (string $puzzle, string $set): string => "UPDATE competition_round_puzzle SET hide_until_round_starts = true, {$set} WHERE round_id = {$a5} AND puzzle_id = '{$puzzle}'";

        yield 'scheduled reveal still ahead' => [[$secret(PuzzleFixture::PUZZLE_1000_05, "reveal_mode = 'scheduled', reveal_at = " . TestClock::SQL_NOW . " + INTERVAL '1 day', hide_mode = 'entirely'")], 2, 0];
        yield 'scheduled reveal past' => [[$secret(PuzzleFixture::PUZZLE_1000_05, "reveal_mode = 'scheduled', reveal_at = " . TestClock::SQL_NOW . " - INTERVAL '1 hour', hide_mode = 'entirely'")], 3, 0];
        yield 'stopwatch reveal never started' => [[$secret(PuzzleFixture::PUZZLE_5000, "reveal_mode = 'stopwatch', reveal_at = NULL, hide_mode = 'entirely'")], 2, 0];
        yield 'stopwatch reveal never started, picture only' => [[$secret(PuzzleFixture::PUZZLE_5000, "reveal_mode = 'stopwatch', reveal_at = NULL, hide_mode = 'image_only'")], 3, 1];
        yield 'automatic reveal after a start still ahead' => [[
            $secret(PuzzleFixture::PUZZLE_1000_05, "reveal_mode = 'automatic', hide_mode = 'entirely'"),
            "UPDATE competition_round SET starts_at = " . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = {$a5}",
        ], 2, 0];
        yield 'unboxed round before its first publish' => [["UPDATE competition_round SET unboxed = true, results_first_published_at = NULL WHERE id = {$a5}"], 3, 3];
        yield 'unboxed puzzle before the first publish' => [["UPDATE competition_round_puzzle SET unboxed = true WHERE round_id = {$a5} AND puzzle_id = '" . PuzzleFixture::PUZZLE_5000 . "'"], 3, 1];
        yield 'the puzzle hidden site-wide' => [["UPDATE puzzle SET hide_until = " . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = '" . PuzzleFixture::PUZZLE_1000_05 . "'"], 2, 0];
        yield 'the puzzle\'s picture hidden site-wide' => [["UPDATE puzzle SET hide_image_until = " . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = '" . PuzzleFixture::PUZZLE_5000 . "'"], 3, 1];
    }

    /**
     * Parity with the event pages' rule (RoundPuzzlesVisibleNow) for every way a round puzzle is kept back - for the
     * public block and the organiser's page alike (organisers included, like every surface showing a round's puzzles).
     *
     * @param list<string> $setup
     */
    #[DataProvider('hidingRules')]
    public function testTheBlockFollowsTheEventPagesRuleForEveryReveal(array $setup, int $shownCount, int $withoutPicture): void
    {
        foreach ($setup as $statement) {
            $this->database->executeStatement($statement);
        }

        $this->changed();
        $weekFive = [PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_1000_05];
        $expected = [];

        foreach (self::getContainer()->get(RoundPuzzlesVisibleNow::class)->forRound(LeagueFixture::round('a', 'competitive', 5), TestClock::now())->puzzles as $puzzle) {
            $expected[$puzzle->puzzleId] = $puzzle->imageHidden;
        }

        ksort($expected);
        self::assertSame([$shownCount, $withoutPicture], [count($expected), count(array_filter($expected))], 'No canary: the rule hides something else than this case means to');
        $crawler = $this->browser->request('GET', self::PAGE);
        $shown = [];

        foreach (self::panel($crawler, 0)->filter('[data-league-puzzle]') as $card) {
            $card = new Crawler($card);
            $puzzleId = (string) $card->attr('data-league-puzzle');

            if (in_array($puzzleId, $weekFive, true)) {
                $shown[$puzzleId] = $card->filter('a')->count() === 0;
            }
        }

        ksort($shown);
        self::assertSame($expected, $shown);

        $content = (string) $this->browser->getResponse()->getContent();
        foreach (array_diff($weekFive, array_keys($expected)) as $hiddenId) {
            self::assertStringNotContainsString($hiddenId, $content);
        }

        // The organiser's page lists exactly the same puzzles
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', self::PUZZLES);
        $listed = array_values(array_intersect($weekFive, $crawler->filter('[data-league-puzzle-row]')->each(static fn (Crawler $row): string => (string) $row->attr('data-league-puzzle-row'))));
        sort($listed);
        self::assertSame(array_keys($expected), $listed);
    }

    public function testEnterTimesOnlyNextToNightsTheOrganiserMayEdit(): void
    {
        // A published night of an event nobody of the league edits (WJPC 2024 has no maintainer) in week 1
        $this->database->executeStatement('INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up) VALUES (:id, :week, :round, :division, false)', [
            'id' => Uuid::uuid7()->toString(),
            'week' => LeagueFixture::week(1),
            'round' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION,
            'division' => self::COMPETITIVE,
        ]);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        foreach ([self::MANAGE, self::MANAGE . '/weeks'] as $url) {
            $crawler = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $link = $crawler->filter(sprintf('[data-league-enter-times="%s"]', LeagueFixture::round('a', 'competitive', 1)));
            self::assertCount(1, $link, $url);
            self::assertSame('/en/live-results/' . LeagueFixture::round('a', 'competitive', 1) . '?return=' . $url . '&return_title=' . rawurlencode(LeagueFixture::LEAGUE_PAIRS_NAME), $link->attr('href'));
            self::assertSame('false', $link->attr('data-turbo'));
            self::assertCount(0, $crawler->filter(sprintf('[data-league-enter-times="%s"]', CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION)), $url);
        }

        // The night itself is listed on the overview - without the link
        $crawler = $this->browser->request('GET', self::MANAGE);
        self::assertCount(1, $crawler->filter(sprintf('[data-league-night="%s"]', CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION)));
    }

    private function changed(): void
    {
        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);
    }

    private function shareWeekFive(): void
    {
        // A shared night = one row per division (as the weeks page writes it): add Relaxed's rows next to Competitive's
        foreach (['a', 'b'] as $venue) {
            $this->database->executeStatement('INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up) VALUES (:id, :week, :round, :division, false)', [
                'id' => Uuid::uuid7()->toString(),
                'week' => LeagueFixture::week(5),
                'round' => LeagueFixture::round($venue, 'competitive', 5),
                'division' => self::RELAXED,
            ]);
        }

        $this->changed();
    }

    private function addRoundPuzzle(string $roundId, string $puzzleId): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts) VALUES (:id, :round, :puzzle, false)', ['id' => $id, 'round' => $roundId, 'puzzle' => $puzzleId]);
        $this->changed();

        return $id;
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<string>
     */
    private function byName(array $puzzleIds): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn('SELECT id FROM puzzle WHERE id IN (:a, :b) ORDER BY name, id', ['a' => $puzzleIds[0], 'b' => $puzzleIds[1]]);

        return $ids;
    }

    private static function text(mixed $value): string
    {
        self::assertTrue(is_string($value) || is_int($value));

        return (string) $value;
    }

    private static function panel(Crawler $crawler, int $index): Crawler
    {
        return $crawler->filter('[data-league-table]')->eq($index);
    }

    /**
     * @return list<string>
     */
    private static function puzzleIds(Crawler $crawler, int $panel): array
    {
        return self::panel($crawler, $panel)->filter('[data-league-puzzle]')->each(static fn (Crawler $card): string => (string) $card->attr('data-league-puzzle'));
    }

    /**
     * @return list<array{string, string, string}> place, team, time
     */
    private static function topRows(Crawler $crawler, string $puzzleId): array
    {
        return self::panel($crawler, 0)->filter(sprintf('[data-league-puzzle="%s"] [data-league-puzzle-top-row]', $puzzleId))->each(static fn (Crawler $row): array => [
            (string) $row->attr('data-league-puzzle-top-place'),
            trim($row->filter('[data-league-puzzle-top-team]')->text()),
            trim($row->filter('[data-league-puzzle-top-time]')->text()),
        ]);
    }

    private static function automatic(Crawler $crawler, string $puzzleId, string $divisionId): string
    {
        return (string) $crawler->filter(sprintf('[data-league-puzzle-row="%s"] [data-league-puzzle-choice="%s"]', $puzzleId, $divisionId))->attr('data-league-puzzle-automatic');
    }
}
