<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\Message\ChangeEstimatesLineUp;
use SpeedPuzzling\Web\Message\FitGroupPredictionModel;
use SpeedPuzzling\Web\MessageHandler\BackfillFeedEventsHandler;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\FitsThePredictionModel;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeLineUpEstimateSource;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\EstimatesLineUpPeople;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Pair/team estimates on the pages (docs/features/pair-team-predictions/README.md, steps 4-5): the puzzle page card with
 * Solo · Pair · Team, the chooser, "Estimates for" and the lists - and what each costs. Most tests run against
 * FakeLineUpEstimateSource (made-up estimates of every shape, one statement per call - the test DB has no v2 fit);
 * with `real` it hands over to the forward path, GroupLineUpEstimateSource, for the budgets and the real render.
 */
final class LineUpEstimatesDisplayTest extends WebTestCase
{
    use ComparisonSeeding;
    use FitsThePredictionModel;
    use LiveComponentBrowserRequests;
    use QueryCountAssertions;

    private const string RANGE = '/^[\d:]+–[\d:]+ (min|h)$/';
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FREE = PlayerFixture::PLAYER_REGULAR;
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_02;
    private const string IOS_UA = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []';
    private const string ANDROID_UA = 'Mozilla/5.0 (Linux; Android 14) MySpeedPuzzling Android/1.0; Hotwire Native Android; Turbo Native Android; bridge-components: []';

    /** The stand-in's statement - one per line-up estimated */
    private const string FAKE = FakeLineUpEstimateSource::STATEMENT_MARKER;

    /** The forward path's one statement (GetLineUpEstimateInputs) */
    private const string FORWARD_PATH = 'line_up_players AS MATERIALIZED';

    public function testAGuestGetsNoCardAndNoLineUpStatement(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $this->startCountingQueries($browser);

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="estimate-card-frame"], [data-testid="line-up-sheet"]'));
        self::assertSame(0, $this->statementsWith($browser, self::FAKE));
        self::assertSame(0, $this->statementsWith($browser, 'habit AS MATERIALIZED ('), 'no line-ups read for a guest');

        $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=pair');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAFreePlayerKeepsTheLockWithoutTabs(): void
    {
        // PLAYER_REGULAR has a pair (with PLAYER_PRIVATE) - still nothing but the lock
        $browser = $this->browser(self::FREE);
        $this->startCountingQueries($browser);

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '?estimates=pair');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="estimate-card-locked"]'));
        self::assertCount(0, $page->filter('[data-testid="estimate-card-tabs"], [data-testid="estimate-card-line-up"]'));
        self::assertCount(0, $page->filter('.puzzle-category-types'), 'only Solo has results, nothing to switch to');
        self::assertStringContainsString('"category":"solo"', (string) $page->filter('[data-live-name-value="PuzzleTimes"]')->attr('data-live-props-value'), 'the times start on Solo as well');
        self::assertSame(0, $this->statementsWith($browser, self::FAKE));

        $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', '/en/estimates-for');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAMemberWhoSwitchedPredictionsOffGetsNoTabs(): void
    {
        $this->connection()->executeStatement('UPDATE player SET time_predictions_opted_out = true WHERE id = :id', ['id' => self::MEMBER]);
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('#puzzleInsights [data-testid="predictions-off"]'));
        self::assertCount(0, $page->filter('[data-testid="estimate-card-tabs"], [data-testid="line-up-sheet"]'));
    }

    public function testTheCardOpensOnTheKindOfTheLast30DaysWithThePairsEstimate(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();
        $this->startCountingQueries($browser);

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);

        self::assertResponseIsSuccessful();
        $card = $page->filter('[data-testid="estimate-card"]');
        self::assertSame('pair', $card->attr('data-tab'), 'D3: most of the last 30 days were pair results');
        self::assertSame('true', $page->filter('[data-testid="estimate-card-tab-pair"]')->attr('aria-current'));
        self::assertStringContainsString('with Anna Lineup', $card->filter('[data-testid="estimate-card-line-up"]')->text());
        self::assertStringContainsString('12 together · measured', $card->filter('[data-testid="estimate-card-line-up-state"]')->text());
        self::assertSame('Most likely for you two', $card->filter('[data-testid="estimate-card-line-up-title"]')->text());
        self::assertMatchesRegularExpression(self::RANGE, $card->filter('[data-testid="estimate-card-zones"] .range-bar__range')->text(), 'a measured estimate: the range on its zones');
        self::assertStringNotContainsString('≈', $card->text(), 'no single time');
        self::assertMatchesRegularExpression('/^You solo: [\d:]+–[\d:]+ (min|h)$/', trim($card->filter('[data-testid="estimate-card-alone"]')->text()));
        self::assertStringNotContainsString('est-card--estimated', (string) $card->attr('class'));
        self::assertCount(0, $card->filter('.est-card__info'), 'no sign of a window where no tap opens one');
        self::assertCount(1, $page->filter('[data-testid="line-up-sheet"]'), 'the web sheet, once per page');
        self::assertSame(1, $this->statementsWith($browser, self::FAKE), 'one estimate statement for the shown line-up');
        self::assertSame(1, $this->statementsWith($browser, 'habit AS MATERIALIZED ('), 'one statement for the line-ups');
    }

    /** One switch for the prediction and everybody's times (docs/features/insights/estimates.md "One switch") */
    public function testTheTimesOpenOnTheCardsTabAndRenderAgainWithoutTheCard(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertSame(['duo'], $this->openTimes($page));
        self::assertCount(1, $page->filter('.puzzle-category-types'), 'one switch on the page');
        self::assertCount(0, $page->filter('[data-testid="estimate-card-frame"] [name="tab"]'), 'none on the card');
        self::assertCount(0, $page->filter('.puzzle-category-types .disabled'), 'the card has something to say about every kind');
        self::assertCount(1, $page->filter('#puzzle-estimate[data-live-ignore] [data-testid="estimate-card"]'));

        // A tap: the times change, the card's box comes back empty (the browser keeps what is in it) and nothing is estimated
        $root = $page->filter('[data-live-name-value="PuzzleTimes"]');
        $this->startCountingQueries($browser);
        $times = $this->browserLiveRequest($browser, $root, 'changeResultsCategory', args: ['category' => 'group']);
        self::assertSame(['group'], $this->openTimes($times));
        self::assertCount(1, $times->filter('#puzzle-estimate[data-live-ignore]'));
        self::assertCount(0, $times->filter('[data-testid="estimate-card"]'));
        self::assertCount(3, $times->filter('form [name="tab"]'), 'still the switch of the card as well');
        self::assertCount(0, $times->filter('.puzzle-category-types .disabled'));
        self::assertSame(0, $this->statementsWith($browser, self::FAKE));
        self::assertSame(0, $this->statementsWith($browser, 'habit AS MATERIALIZED ('));
    }

    /**
     * The puzzle page's budget: + 1 statement for the line-ups (only for a member who has any - the profile row says so),
     * + 1 for the shown line-up's estimate (the forward path's one statement) on a Pair / Team tab
     */
    public function testThePuzzlePageCostsOneStatementForTheLineUpsAndOneForThePairsEstimate(): void
    {
        $browser = $this->browser(self::MEMBER);
        $url = '/en/puzzle/' . self::PUZZLE;
        // The first request of a session does more (the session itself, …)
        $browser->request('GET', $url);

        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        $withoutLineUps = $this->queryCount($browser);

        $this->seedLineUps();

        $this->startCountingQueries($browser);
        $browser->request('GET', $url . '?estimates=solo');
        $soloTab = $this->queryCount($browser);
        $soloStatements = $this->executedSql($browser);

        $this->startCountingQueries($browser);
        $browser->request('GET', $url);

        self::assertSame($withoutLineUps + 1, $soloTab, "the line-ups: {$withoutLineUps} → {$soloTab}");
        // The times open on Pair too - without a pair's row here, so its applause and comment counts are not even read
        self::assertSame(['SELECT 1 AS ' . self::FAKE], array_values(array_diff($this->executedSql($browser), $soloStatements)), "only the pair's estimate comes on top");
        self::assertLessThanOrEqual($soloTab + 1, $this->queryCount($browser));
    }

    /**
     * The same budgets with the real source (GroupLineUpEstimateSource): one statement per call - the puzzle page's
     * line-up, every row of the chooser together, a whole list. The test database has no v2 fit, so nothing is
     * estimated: the chooser still lists every line-up, without a time.
     */
    public function testWithTheForwardPathEachSurfaceRunsOneEstimateStatement(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$pair] = $this->seedLineUps(withSecondPair: true);
        $browser->disableReboot();
        $this->fake($browser)->real = true;
        $browser->request('GET', '/en/puzzle/' . self::PUZZLE);

        $this->startCountingQueries($browser);
        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertSame('pair', $page->filter('[data-testid="estimate-card"]')->attr('data-tab'));
        self::assertSame(1, $this->statementsWith($browser, self::FORWARD_PATH), 'the puzzle page: one statement for the shown line-up');
        self::assertSame(0, $this->statementsWith($browser, self::FAKE));
        self::assertCount(1, $page->filter('[data-testid="estimate-card-line-up-none"]'), 'no fit, no estimate - said calmly');

        $this->startCountingQueries($browser);
        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        self::assertCount(2, $frame->filter('[data-testid="line-up-row"]'), 'a line-up without an estimate is still a row');
        self::assertSame(1, $this->statementsWith($browser, self::FORWARD_PATH), 'the chooser: every row in one statement');

        $this->connection()->executeStatement('UPDATE player SET estimates_line_up_team_id = :team WHERE id = :id', ['team' => $pair, 'id' => self::MEMBER]);
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/wish-list/' . self::MEMBER);
        self::assertSame(1, $this->statementsWith($browser, self::FORWARD_PATH), 'a list: one statement for all its puzzles');
        self::assertSame(0, $this->statementsWith($browser, 'listed AS ('), 'instead of the solo statement');
    }

    /**
     * The real forward path end to end: a v2 fit and its stored state (the daily FitGroupPredictionModel) put the
     * pair's time on the card and a time on every chooser row - the shape GroupLineUpEstimateSourceTest checks, here
     * rendered. The fixtures' few results fit no windows, so the stored fit gets some, as in that test.
     */
    public function testWithAFitAndItsStoredStateTheCardAndTheChooserShowRealTimes(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps(withSecondPair: true);
        $this->fitGroupModelWithWindows($browser);
        $browser->disableReboot();
        $this->fake($browser)->real = true;

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        $card = $page->filter('[data-testid="estimate-card"]');
        self::assertSame('pair', $card->attr('data-tab'));
        self::assertCount(1, $card->filter('[data-testid="estimate-card-line-up"]'));
        self::assertCount(0, $card->filter('[data-testid="estimate-card-line-up-none"]'), 'a fit and a stored state: an estimate');
        self::assertMatchesRegularExpression(self::RANGE, $card->filter('.range-bar__range')->text());
        $rough = $card->filter('[data-testid="estimate-card-line-up-rough"]')->count() > 0;
        self::assertCount($rough ? 0 : 1, $card->filter('[data-testid="estimate-card-zones"]'), 'the zones only when not rough');

        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        $rows = $frame->filter('[data-testid="line-up-row"]');
        self::assertCount(2, $rows);
        $rows->each(static function (Crawler $row): void {
            self::assertCount(0, $row->filter('.lu-row__no-time'), 'every row carries its time');
            self::assertMatchesRegularExpression('/[\d:]+–[\d:]+ (min|h)/', $row->filter('.lu-row__time')->text());
        });
    }

    /**
     * One pair or team, one "together" number everywhere (docs/features/pair-team-predictions/README.md "One 'together'
     * count"): the real forward path, and after the nightly fit the pair adds two results, one that needs verification
     * and one unfinished competition result - so the model's count (12 at its fit), every result (16) and the printed
     * count (14: completed, not waiting for verification) all differ. The measured card's state line and basis
     * sentence, the chooser row, a list line's sheet, the Pairs & teams card, the Insights row and a rough card (a
     * puzzle without any difficulty) all say 14; the team says its own 3 in its chooser row and in Insights (its card no other number).
     */
    public function testOnePairOrTeamShowsTheSameTogetherCountEverywhere(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$pair, $team] = $this->seedLineUps();
        $this->fitGroupModelWithWindows($browser);
        $experience = $this->connection()->fetchOne(
            'SELECT results FROM group_prediction_team_state WHERE model_version = :v AND team_id = :team',
            ['v' => GroupPredictionModel::MODEL_VERSION, 'team' => $pair],
        );
        self::assertIsInt($experience);
        self::assertSame(12, $experience, 'The model counted 12 results of the pair at its fit');

        // After the fit: two more results, one waiting for verification, one unfinished - and one more for the team
        $now = TestClock::now();
        $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_03, 2500, $now->modify('-30 minutes'), teamId: $pair);
        $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_04, 2600, $now->modify('-20 minutes'), teamId: $pair);
        $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_05, 900, $now->modify('-15 minutes'), suspicious: true, teamId: $pair);
        $unfinished = $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_1000_01, null, $now->modify('-10 minutes'), teamId: $pair);
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET pieces_placed = 400, seconds_spent = 3600 WHERE id = :id', ['id' => $unfinished]);
        $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_05, 2000, $now->modify('-5 minutes'), teamId: $team);
        self::assertSame(16, $this->connection()->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE puzzling_team_id = :team', ['team' => $pair]), 'every result of the pair');

        $browser->disableReboot();
        $this->fake($browser)->real = true;

        // The measured pair on the puzzle page
        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        $card = $page->filter('[data-testid="estimate-card"]');
        self::assertSame('pair', $card->attr('data-tab'));
        self::assertCount(0, $card->filter('[data-testid="estimate-card-line-up-rough"]'), 'No canary: the pair\'s estimate must be measured');
        self::assertSame('14 together · measured', trim($card->filter('[data-testid="estimate-card-line-up-state"]')->text()));
        self::assertStringNotContainsString('results together', $card->text(), 'said once, beside the names');
        self::assertDoesNotMatchRegularExpression('/\b(12|16)\b (results )?together/', $card->text(), 'neither the model\'s count nor every result');

        // The chooser
        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        self::assertStringContainsString('14 together', $frame->filter('[data-testid="line-up-row"]')->first()->filter('.lu-row__facts')->text());

        // A list line's sheet with the pair in "Estimates for" - the card's puzzle on the wishlist too
        $this->connection()->executeStatement('UPDATE player SET estimates_line_up_team_id = :team WHERE id = :id', ['team' => $pair, 'id' => self::MEMBER]);
        $this->connection()->executeStatement(
            'INSERT INTO wish_list_item (id, added_at, player_id, puzzle_id) VALUES (:id, ' . TestClock::SQL_NOW . ', :player, :puzzle) ON CONFLICT DO NOTHING',
            ['id' => Uuid::uuid7()->toString(), 'player' => self::MEMBER, 'puzzle' => self::PUZZLE],
        );
        $lines = $browser->request('GET', '/en/wish-list/' . self::MEMBER)->filter('[data-testid="estimate-line"][data-basis="line-up"]');
        self::assertGreaterThan(0, $lines->count(), 'No canary: the wishlist shows no line-up estimates.');
        $bases = $lines->each(static fn (Crawler $line): string => (string) $line->attr('data-estimate-sheet-basis-value'));
        self::assertContains('From your 14 results together.', $bases, 'the card\'s puzzle, measured: the same number');
        foreach ($bases as $basis) {
            self::assertDoesNotMatchRegularExpression('/\b(12|16) results together/', $basis);
        }

        // Pairs & teams
        $cards = $browser->request('GET', '/en/pairs-and-teams')->filter('[data-team-id="' . $pair . '"]');
        self::assertCount(1, $cards);
        self::assertStringContainsString('14', $cards->text());
        self::assertStringNotContainsString('16', $cards->text());

        // Insights "How you do together"
        $insights = $browser->request('GET', '/en/insights/pairs-and-teams?period=all', server: ['HTTP_TURBO_FRAME' => 'insights-frame']);
        $counts = $insights->filter('[data-testid="insights-together-count"]')->each(static fn (Crawler $count): string => trim($count->text()));
        self::assertContains('14 results together', $counts);
        self::assertContains('3 results together', $counts, 'the team, the same number as its card and chooser row');

        // A rough estimate (D5 - the gate: a puzzle without any difficulty): never "measured", the same 14
        $this->connection()->executeStatement('DELETE FROM puzzle_difficulty WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_1000_02]);
        $this->connection()->executeStatement('DELETE FROM puzzle_difficulty_estimate WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_1000_02]);
        $roughCard = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02 . '/estimate-card?tab=pair', server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertCount(1, $roughCard->filter('[data-testid="estimate-card-line-up-rough"]'), 'No canary: the pair\'s estimate here must be rough');
        self::assertSame('14 together', trim($roughCard->filter('[data-testid="estimate-card-line-up-state"]')->text()));
        self::assertSame('puzzle', $roughCard->filter('[data-testid="estimate-card-line-up-rough"]')->attr('data-rough-reason'), '14 results together: the puzzle is the reason');

        // The team (a guest: the model has no results of it, so its estimate rests on each person's pace and its card
        // prints no count at all - never another number); its chooser row says its own 3, as Insights did
        $teamCard = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=team', server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertCount(1, $teamCard->filter('[data-testid="estimate-card-line-up-state"]'), 'No canary: the team has an estimate');
        self::assertDoesNotMatchRegularExpression('/\\b(?!3\\b)\\d+ (results )?together/', $teamCard->text());
        $teamRows = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=team', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser'])->filter('[data-testid="line-up-row"]');
        self::assertStringContainsString('3 together', $teamRows->first()->filter('.lu-row__facts')->text());
    }

    public function testARoughTeamEstimateIsDashedWithAQuestionMarkAndNeverMeasured(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();

        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=team', server: ['HTTP_TURBO_FRAME' => 'estimate-card']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $frame->filter('turbo-frame#estimate-card'));
        $card = $frame->filter('[data-testid="estimate-card"]');
        self::assertSame('team', $card->attr('data-tab'));
        self::assertStringContainsString('est-card--estimated', (string) $card->attr('class'), 'D5: dashed outline');
        self::assertCount(0, $card->filter('.est-card__info'), 'no sign of a window where no tap opens one');
        self::assertSame('For your team (estimated)', $card->filter('[data-testid="estimate-card-line-up-title"]')->text());
        // The team has a guest (Grandma): the rough sentence says why, by name, without a gendered pronoun
        $rough = $card->filter('[data-testid="estimate-card-line-up-rough"]');
        self::assertSame('guest', $rough->attr('data-rough-reason'));
        self::assertSame('A rough estimate · Grandma is a guest, so we have no solo times for them yet. It gets sharper with every result you add together.', trim($rough->text()));
        // STATUS.md "Gate verdict": v2's 50 % window misses badly on the rough slices - only the 80 % range, no zones
        self::assertCount(0, $card->filter('[data-testid="estimate-card-zones"], .range-bar__zone'));
        $range = $card->filter('[data-testid="estimate-card-line-up-rough-range"]');
        self::assertSame('Our rough guess', $range->filter('.range-bar__label')->text());
        self::assertMatchesRegularExpression(self::RANGE, $range->filter('.range-bar__range')->text());
        $state = $card->filter('[data-testid="estimate-card-line-up-state"]')->text();
        self::assertStringContainsString('2 together', $state);
        self::assertStringNotContainsString('measured', $state, 'a rough estimate is never "measured"');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    public function testAStoredLineUpWinsOverTheHabitOfTheLast30Days(): void
    {
        $browser = $this->browser(self::MEMBER);
        [, $team] = $this->seedLineUps();

        // D3 alone would open Pair (most of the last 30 days); the stored team is an explicit choice
        $this->connection()->executeStatement('UPDATE player SET estimates_line_up_team_id = :team WHERE id = :id', ['team' => $team, 'id' => self::MEMBER]);
        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertSame('team', $page->filter('[data-testid="estimate-card"]')->attr('data-tab'));
        self::assertStringContainsString('Tom Lineup', $page->filter('[data-testid="estimate-card-line-up"]')->text());

        // The team is rough (a guest): a list line's sheet gets the wider range only, said once
        $wishlist = $browser->request('GET', '/en/wish-list/' . self::MEMBER);
        $sheets = $wishlist->filter('[data-basis="line-up"][data-estimate-sheet-range80-value]');
        self::assertGreaterThan(0, $sheets->count());
        foreach ($sheets as $sheet) {
            self::assertInstanceOf(\DOMElement::class, $sheet);
            self::assertSame('', $sheet->getAttribute('data-estimate-sheet-likely-value'));
            self::assertSame('', $sheet->getAttribute('data-estimate-sheet-range80-value'));
            self::assertStringEndsWith(' for your team', $sheet->getAttribute('data-estimate-sheet-time-value'));
            self::assertStringStartsWith('A rough estimate · Grandma is a guest', $sheet->getAttribute('data-estimate-sheet-basis-value'), 'the sheet says why, like the card');
        }

        // Unset (null - "Solo" and "never chosen" are the same value) = D3 again
        $this->connection()->executeStatement('UPDATE player SET estimates_line_up_team_id = NULL WHERE id = :id', ['id' => self::MEMBER]);
        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertSame('pair', $page->filter('[data-testid="estimate-card"]')->attr('data-tab'));
    }

    /**
     * The tab chosen on the card is remembered (a player's report, 2026-12-19: "if you change to single from pair and
     * reload you are moved back to pair mode") - for every puzzle, through the form the page itself renders
     */
    public function testTheTabChosenOnTheCardSurvivesAReloadOnEveryPuzzle(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();

        self::assertSame('pair', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE), 'D3 while nothing was chosen');

        self::assertSame('solo', $this->chooseTab($browser, 'solo'), "the card's frame shows it at once");
        self::assertSame('solo', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE), 'a reload keeps it');
        self::assertSame('solo', $this->tabOf($browser, '/en/puzzle/' . PuzzleFixture::PUZZLE_500_03), 'the next puzzle too');

        self::assertSame('pair', $this->chooseTab($browser, 'pair'));
        self::assertSame('pair', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE));
    }

    /**
     * The same report: "you always go to the puzzle in pair mode even if the result clicked was single"
     */
    public function testThePuzzleOpenedFromAResultShowsTheKindOfThatResultUntilAnotherTabIsChosen(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$pair] = $this->seedLineUps();
        $browser->disableReboot();
        $clock = $browser->getContainer()->get(ClockInterface::class);
        $stranger = $this->seedPlayer('Solo Stranger');
        $solo = $this->seedTime($stranger, self::PUZZLE, 3000, TestClock::now()->modify('-1 day'));
        $together = $this->seedTime(self::MEMBER, self::PUZZLE, 2000, TestClock::now()->modify('-1 day'), teamId: $pair);

        $fromSolo = $this->puzzleLinkOf($browser, $solo);
        self::assertSame('solo', $this->tabOf($browser, $fromSolo), 'a solo result opens Solo, whatever the habit');
        self::assertSame('pair', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE), 'following a result remembers nothing');

        // The address stays the page's own, also for the apps' pull to refresh: a tab tapped later wins over it
        $clock->sleep(5);
        $this->chooseTab($browser, 'pair');
        self::assertSame('pair', $this->tabOf($browser, $fromSolo), 'a reload after switching stays on the chosen tab');

        // The next result opened says its own kind again
        $clock->sleep(5);
        self::assertSame('solo', $this->tabOf($browser, $this->puzzleLinkOf($browser, $solo)));
        $clock->sleep(5);
        $this->chooseTab($browser, 'solo');
        $clock->sleep(5);
        self::assertSame('pair', $this->tabOf($browser, $this->puzzleLinkOf($browser, $together)));

        // A tab tapped and a line-up picked in the apps' chooser within the same second: the line-up picked wins
        $chosenNow = $clock->now()->getTimestamp();
        $this->chooseTab($browser, 'solo');
        self::assertSame('pair', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE . '?estimates=pair&estimates_at=' . $chosenNow));

        // The apps' chooser visits the page with its choice: the same rule, and a made-up time is an ordinary address
        self::assertSame('pair', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE . '?estimates=pair'));
        self::assertSame('solo', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE . '?estimates=pair&estimates_at=1'));
        self::assertSame('pair', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE . '?estimates=pair&estimates_at[]=1'));
    }

    /**
     * The lists whose rows link a result's puzzle straight to its page say the kind too, the same on every load
     */
    public function testTheListsOfResultsLinkThePuzzleWithTheKindOfTheResult(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$pair] = $this->seedLineUps();
        $now = TestClock::now();
        $solo = $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_04, 3000, $now->modify('-10 minutes'));
        $together = $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_05, 2000, $now->modify('-5 minutes'), teamId: $pair);
        $soloLink = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_04 . '?estimates_result=solo&estimates_at=0';
        $pairLink = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_05 . '?estimates_result=pair&estimates_at=0';
        $links = static fn (string $url): array => $browser->request('GET', $url)->filter('a')->each(static fn (Crawler $a): string => (string) $a->attr('href'));

        // The feed reads its own log of finishes
        $backfill = $browser->getContainer()->get(BackfillFeedEventsHandler::class);
        $backfill(new BackfillFeedEvents($now->modify('-10 minutes')->format('Y-m-d')));

        $lists = [
            'a profile' => ['/en/player-profile/' . self::MEMBER, [$soloLink]],
            'recent activity' => ['/en/recent-activity', [$soloLink, $pairLink]],
            'My activity' => ['/en/my/activity', [$soloLink, $pairLink]],
            'the feed' => ['/en/hub', [$soloLink, $pairLink]],
            'the pairs board' => ['/en/ladder/pairs/500-pieces', [$pairLink]],
        ];

        foreach ($lists as $list => [$url, $expected]) {
            $found = $links($url);
            self::assertResponseIsSuccessful($list);

            foreach ($expected as $link) {
                self::assertContains($link, $found, $list);
            }
        }

        foreach ([$solo => $soloLink, $together => $pairLink] as $timeId => $link) {
            self::assertContains($link, $links('/en/result/' . $timeId));
        }

        $chosenAt = $browser->getContainer()->get(ClockInterface::class)->now()->getTimestamp();
        $this->chooseTab($browser, 'solo');
        self::assertContains('/en/puzzle/' . PuzzleFixture::PUZZLE_500_05 . '?estimates_result=pair&estimates_at=' . $chosenAt, $links('/en/result/' . $together), 'the choice the link knows about');
    }

    public function testAKindWithoutALineUpIsNeitherRememberedNorOpenedFromAResult(): void
    {
        $browser = $this->browser(self::MEMBER);
        [, $team] = $this->seedLineUps();
        $this->chooseTab($browser, 'solo');
        $this->connection()->executeStatement('DELETE FROM puzzle_solving_time WHERE puzzling_team_id = :team', ['team' => $team]);
        $this->connection()->executeStatement('DELETE FROM puzzling_team_member WHERE team_id IN (SELECT id FROM puzzling_team WHERE size >= 3) AND player_id = :id', ['id' => self::MEMBER]);

        self::assertSame('team', $this->chooseTab($browser, 'team'), 'the empty tab still opens');
        self::assertSame('solo', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE), 'but the earlier choice stays');
        self::assertSame('solo', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE . '?estimates_result=team'));
    }

    /**
     * "Estimates for" and the card's tab are both explicit choices - the later one wins
     */
    public function testTheLaterOfTheCardsTabAndEstimatesForWins(): void
    {
        $browser = $this->browser(self::MEMBER);
        [, $team] = $this->seedLineUps();
        $bus = $browser->getContainer()->get(MessageBusInterface::class);

        $this->chooseTab($browser, 'solo');
        $bus->dispatch(new ChangeEstimatesLineUp(self::MEMBER, $team));
        self::assertSame('team', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE));

        $this->chooseTab($browser, 'pair');
        self::assertSame('pair', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE));

        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeEstimatesLineUp(self::MEMBER, null));
        self::assertSame('solo', $this->tabOf($browser, '/en/puzzle/' . self::PUZZLE), 'Solo chosen there is not "never chosen"');
    }

    public function testOnlyAMemberWithLineUpsGetsTheResultsKindInThePuzzleLink(): void
    {
        $browser = $this->browser(self::FREE);
        $time = $this->seedTime($this->seedPlayer('Solo Stranger'), self::PUZZLE, 3000, TestClock::now()->modify('-1 day'));
        self::assertSame('/en/puzzle/' . self::PUZZLE, $this->puzzleLinkOf($browser, $time), 'a free player');
        $feed = (string) $browser->request('GET', '/en/hub')->html();
        self::assertStringNotContainsString('estimates_result', $feed);

        $browser->restart();
        self::assertSame('/en/puzzle/' . self::PUZZLE, $this->puzzleLinkOf($browser, $time), 'a guest');

        $browser->request('POST', '/en/puzzle/' . self::PUZZLE . '/estimate-card', ['tab' => 'solo']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheSoloTabIsTheSoloCardWithoutALineUpEstimate(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();
        $this->startCountingQueries($browser);

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '?estimates=solo');

        $card = $page->filter('[data-testid="estimate-card"]');
        self::assertSame('solo', $card->attr('data-tab'));
        // The viewer's own best leads: no faster time is expected of them here (OwnBestOutlook)
        self::assertStringStartsWith('33:20 Your best here', $page->filter('[data-testid="puzzle-me"] [data-testid="estimate-card-own-best"]')->text());
        self::assertSame('Our prediction', $card->filter('.range-bar__label')->text());
        self::assertSame(0, $this->statementsWith($browser, self::FAKE));
    }

    public function testATabWithoutLineUpsIsACalmEmptyState(): void
    {
        // PLAYER_ADMIN (member) has no pair or team
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $this->startCountingQueries($browser);

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertSame('solo', $page->filter('[data-testid="estimate-card"]')->attr('data-tab'));
        self::assertSame(0, $this->statementsWith($browser, 'habit AS MATERIALIZED ('), 'no line-ups to read - not one statement more');
        self::assertCount(1, $page->filter('#line-up-sheet'), 'the empty tab\'s "Choose people…" opens the sheet - it must be on the puzzle page');

        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=pair', server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertCount(1, $frame->filter('[data-testid="estimate-card-line-up-empty"]'));
        self::assertStringContainsString('No pair yet', $frame->text());

        // Elsewhere a member without line-ups gets no sheet (nothing opens it - and the pages stay byte-identical)
        $wishlist = $browser->request('GET', '/en/wish-list/' . PlayerFixture::PLAYER_ADMIN);
        self::assertCount(0, $wishlist->filter('#line-up-sheet'));
    }

    /**
     * "No pair yet" is for somebody in no pair: one that is left out (archived, a block) is asked about, never explained
     */
    public function testATabWhoseLineUpsAreLeftOutNeverSaysThereAreNone(): void
    {
        $empty = function (string $player, string $tab): string {
            $frame = $this->browser($player)->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=' . $tab, server: ['HTTP_TURBO_FRAME' => 'estimate-card']);

            return $frame->filter('[data-testid="estimate-card-line-up-empty"]')->text();
        };

        // A pair that is offered, no team
        $this->browser(PlayerFixture::PLAYER_ADMIN);
        $anna = $this->seedPlayer('Anna Lineup');
        $annaPair = $this->seedTeam([PlayerFixture::PLAYER_ADMIN, $anna]);
        $this->seedTime(PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_03, 6300, TestClock::now()->modify('-3 years'), teamId: $annaPair);
        self::assertStringContainsString('No team yet', $empty(PlayerFixture::PLAYER_ADMIN, 'team'));

        // The only pair archived: nothing is left to offer
        $this->archive($annaPair, PlayerFixture::PLAYER_ADMIN);
        self::assertStringContainsString('Who are you puzzling with?', $empty(PlayerFixture::PLAYER_ADMIN, 'pair'));
        self::assertStringContainsString('No team yet', $empty(PlayerFixture::PLAYER_ADMIN, 'team'));

        // The only team is with somebody who blocked the viewer: the same question
        $tom = $this->seedPlayer('Tom Lineup');
        $team = $this->seedTeam([PlayerFixture::PLAYER_ADMIN, $anna, $tom]);
        $this->seedTime(PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_03, 5000, TestClock::now()->modify('-3 years'), teamId: $team);
        $this->seedBlock($tom, PlayerFixture::PLAYER_ADMIN);
        self::assertStringContainsString('Who are you puzzling with?', $empty(PlayerFixture::PLAYER_ADMIN, 'team'));
    }

    public function testNoEstimateTogetherYetIsSaidCalmly(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();
        $browser->disableReboot();
        $this->fake($browser)->silent = true;

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '?estimates=pair');

        self::assertCount(1, $page->filter('[data-testid="estimate-card-line-up-none"]'));
        self::assertCount(1, $page->filter('[data-testid="estimate-card-line-up"]'), 'the chip still says who');
        self::assertCount(1, $page->filter('[data-testid="estimate-card-alone"]'));
    }

    public function testTheChooserListsTheLineUpsWithTheirTimesTheFastestAndTheCurrentOne(): void
    {
        $browser = $this->browser(self::MEMBER);
        [, , $tomPair] = $this->seedLineUps(withSecondPair: true);
        $this->startCountingQueries($browser);

        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $frame->filter('turbo-frame#line-up-chooser'));
        $rows = $frame->filter('[data-testid="line-up-row"]');
        self::assertCount(2, $rows);
        self::assertStringContainsString('with Anna Lineup', $rows->eq(0)->text(), 'the picker\'s order: the recent pair first');
        self::assertStringContainsString('12 together', $rows->eq(0)->text());
        self::assertSame('true', $rows->eq(0)->attr('aria-current'), 'the shown one is ticked');
        self::assertCount(1, $rows->eq(0)->filter('.lu-row__check'));
        self::assertNull($rows->eq(1)->attr('aria-current'));
        self::assertCount(1, $frame->filter('[data-testid="line-up-fastest"]'), 'the fastest of two is labelled');
        $rows->each(static function (Crawler $row): void {
            self::assertMatchesRegularExpression('/[\d:]+–[\d:]+ (min|h)/', trim($row->filter('.lu-row__time')->text()));
            self::assertSame('estimate-card', $row->attr('data-turbo-frame'), 'the web re-renders only the card');
        });
        self::assertStringContainsString('/estimate-card?tab=pair&team=' . $tomPair, (string) $rows->eq(1)->attr('href'));
        self::assertStringContainsString('Choose people', $frame->filter('[data-testid="line-up-chooser-rows"] > li')->first()->filter('[data-testid="line-up-choose-people"]')->text(), '"Choose people…" first - in sight at the apps\' medium detent');
        self::assertSame(1, $this->statementsWith($browser, self::FAKE), 'all the rows in one statement (LineUpEstimateSource::estimatesForLineUps())');
    }

    public function testTheAppsOpenTheChooserAsANativeSheetThatVisitsThePuzzlePage(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$pair] = $this->seedLineUps();

        // The card's chip is a plain link to the sheet route (NativePathConfiguration::PREDICTION_SHEET_ROUTES)
        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE, server: ['HTTP_USER_AGENT' => self::IOS_UA]);
        $chip = $page->filter('a[data-testid="estimate-card-line-up"]');
        self::assertCount(1, $chip);
        self::assertStringContainsString('/line-ups?kind=pair', (string) $chip->attr('href'));
        self::assertCount(0, $page->filter('[data-testid="line-up-sheet"]'), 'no web sheet in the apps');

        $sheet = $browser->request('GET', (string) $chip->attr('href'), server: ['HTTP_USER_AGENT' => self::IOS_UA]);
        self::assertResponseIsSuccessful();
        $row = $sheet->filter('[data-testid="line-up-row"]')->eq(0);
        self::assertSame('replace', $row->attr('data-turbo-action'));
        self::assertSame('_top', $row->attr('data-turbo-frame'), 'a row leaves the sheet\'s frame for the page below');
        self::assertCount(1, $sheet->filter('turbo-frame#line-up-chooser [data-testid="line-up-choose-people"]'), '"Choose people…" swaps the sheet\'s frame in place - no pushed screen');
        self::assertStringContainsString('estimates=pair', (string) $row->attr('href'));
        self::assertStringContainsString('estimates_team=' . $pair, (string) $row->attr('href'));
        self::assertCount(1, $row->filter('.lu-row__check'), 'iOS: a checkmark');

        $sheet = $browser->request('GET', (string) $chip->attr('href'), server: ['HTTP_USER_AGENT' => self::ANDROID_UA]);
        self::assertCount(1, $sheet->filter('[data-testid="line-up-row"]')->eq(0)->filter('.lu-radio--on'), 'Android: a radio');

        // The visit the sheet makes shows that line-up
        $page = $browser->request('GET', (string) $row->attr('href'), server: ['HTTP_USER_AGENT' => self::IOS_UA]);
        self::assertStringContainsString('with Anna Lineup', $page->filter('[data-testid="estimate-card-line-up"]')->text());
    }

    public function testChoosePeopleOnThePairTabListsEveryPersonAsAPairWithItsOwnTime(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$annaPair] = $this->seedLineUps();
        $tomCode = strtoupper($this->codeOf($this->playerNamed('Tom Lineup')));
        $this->startCountingQueries($browser);

        // Web: the sheet's frame swaps to the people, each one a pair row - one tap shows it (Jan 2026-12-12: ticking
        // several people under "Pair" meant comparing pairs, never one team)
        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair&people=1', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $frame->filter('turbo-frame#line-up-chooser'));
        self::assertCount(0, $frame->filter('[data-testid="line-up-people"] input[type="checkbox"], [data-testid="line-up-people-submit"]'), 'no ticking on the Pair tab');
        self::assertStringNotContainsString('Grandma', $frame->text(), 'guests are never offered');
        self::assertCount(1, $frame->filter('[data-testid="line-up-people-back"]'), 'back to the list, in place');

        $rows = $frame->filter('[data-testid="line-up-people-pairs"] [data-testid="line-up-row"]');
        self::assertGreaterThanOrEqual(2, $rows->count());
        $byName = [];
        $rows->each(static function (Crawler $row) use (&$byName): void {
            $byName[trim((string) preg_replace('/\s*fastest$/', '', trim($row->filter('.lu-row__name')->text())))] = $row;
            self::assertSame('estimate-card', $row->attr('data-turbo-frame'));
            self::assertMatchesRegularExpression('/[\d:]+–[\d:]+ (min|h)/', trim($row->filter('.lu-row__time')->text()), 'each pair has its own time');
        });
        self::assertArrayHasKey('with Anna Lineup', $byName);
        self::assertArrayHasKey('with Tom Lineup', $byName);
        self::assertStringContainsString('team=' . $annaPair, (string) $byName['with Anna Lineup']->attr('href'), 'an existing pair keeps its history');
        self::assertStringContainsString('12 together', $byName['with Anna Lineup']->text());
        self::assertSame('true', $byName['with Anna Lineup']->attr('aria-current'), 'the shown pair is ticked here too');
        self::assertStringContainsString('with=' . $tomCode, (string) $byName['with Tom Lineup']->attr('href'), 'a new pair travels as a code, never a player id');
        self::assertStringContainsString('Not puzzled together yet', $byName['with Tom Lineup']->text());
        self::assertSame(1, $this->statementsWith($browser, self::FAKE), 'every pair\'s time in one statement');

        // The new pair on the card, and the chooser opened from it lists it first and ticked - not the default pair
        $card = $browser->request('GET', (string) $byName['with Tom Lineup']->attr('href'), server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertStringContainsString('with Tom Lineup', $card->filter('[data-testid="estimate-card-line-up"]')->text());
        self::assertStringContainsString('est-card--estimated', (string) $card->filter('[data-testid="estimate-card"]')->attr('class'), 'a new line-up is rough');
        self::assertStringContainsString('Not puzzled together yet', $card->filter('[data-testid="estimate-card-line-up-state"]')->text());
        // Registered players only: few results together, no guest named
        $rough = $card->filter('[data-testid="estimate-card-line-up-rough"]');
        self::assertSame('together', $rough->attr('data-rough-reason'));
        self::assertSame('A rough estimate · too few results together so far', trim($rough->text()));
        $chooserUrl = (string) $card->filter('[data-testid="estimate-card-line-up"]')->attr('data-line-up-sheet-url-value');
        self::assertStringContainsString('with=' . $tomCode, $chooserUrl);

        $frame = $browser->request('GET', $chooserUrl, server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        $rows = $frame->filter('[data-testid="line-up-chooser-rows"] [data-testid="line-up-row"]');
        self::assertStringContainsString('with Tom Lineup', $rows->eq(0)->text());
        self::assertSame('true', $rows->eq(0)->attr('aria-current'));
        self::assertCount(1, $frame->filter('[aria-current="true"]'), 'only the shown line-up is ticked');
        self::assertStringContainsString('with=' . $tomCode, (string) $frame->filter('[data-testid="line-up-choose-people"]')->attr('href'));

        // with= codes of an existing pair (a stale URL) carry on as that pair, not as a dropped context
        $annaCode = strtoupper($this->codeOf($this->playerNamed('Anna Lineup')));
        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair&with=' . $annaCode, server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        self::assertStringContainsString('team=' . $annaPair, (string) $frame->filter('[data-testid="line-up-choose-people"]')->attr('href'));

        // A code that is no choice changes nothing
        $card = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=pair&with=NOBODY99', server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertStringContainsString('with Anna Lineup', $card->filter('[data-testid="estimate-card-line-up"]')->text());

        // Apps: the same rows visit the puzzle page below, leaving the sheet's frame; the frame request gets the page
        // (Turbo takes the frame out of it)
        $sheet = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair&people=1', server: ['HTTP_USER_AGENT' => self::IOS_UA, 'HTTP_TURBO_FRAME' => 'line-up-chooser']);
        self::assertCount(1, $sheet->filter('turbo-frame#line-up-chooser [data-testid="line-up-people-pairs"]'));
        self::assertCount(1, $sheet->filter('[data-testid="line-up-people-back"]:not(.web-back)'), 'a step inside the sheet: the only way back to the list');
        $tomRow = $sheet->filter('[data-testid="line-up-row"]')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Tom Lineup'));
        self::assertSame('_top', $tomRow->attr('data-turbo-frame'));
        self::assertSame('replace', $tomRow->attr('data-turbo-action'));
        self::assertStringContainsString('estimates_with=' . $tomCode, (string) $tomRow->attr('href'));
        $page = $browser->request('GET', (string) $tomRow->attr('href'), server: ['HTTP_USER_AGENT' => self::IOS_UA]);
        self::assertStringContainsString('with Tom Lineup', $page->filter('[data-testid="estimate-card-line-up"]')->text());
    }

    /**
     * Archived = "not among my shortcuts": no surface offers the pair, a stored choice of it does not count
     */
    public function testAnArchivedPairIsNeverOfferedOrTickedByItself(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$annaPair, , $tomPair] = $this->seedLineUps(withSecondPair: true);
        self::assertNotNull($tomPair);
        $this->archive($annaPair, self::MEMBER);
        // Chosen before it was archived
        $this->connection()->executeStatement('UPDATE player SET estimates_line_up_team_id = :team WHERE id = :id', ['team' => $annaPair, 'id' => self::MEMBER]);

        $card = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=pair', server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertStringContainsString('with Tom Lineup', $card->filter('[data-testid="estimate-card-line-up"]')->text());

        $rows = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser'])->filter('[data-testid="line-up-row"]');
        self::assertCount(1, $rows);
        self::assertStringContainsString('with Tom Lineup', $rows->text());

        $people = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair&people=1', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        self::assertStringContainsString('with Tom Lineup', $people->filter('[data-testid="line-up-row"][aria-current="true"]')->text());
    }

    public function testAnArchivedPairPickedInChoosePeopleComesWithItsHistory(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$annaPair] = $this->seedLineUps();
        $this->archive($annaPair, self::MEMBER);
        $annaCode = strtoupper($this->codeOf($this->playerNamed('Anna Lineup')));
        $this->startCountingQueries($browser);

        $people = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair&people=1', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        $anna = $people->filter('[data-testid="line-up-row"]')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Anna Lineup'));
        self::assertStringContainsString('12 together', $anna->text());
        self::assertNull($anna->attr('aria-current'));
        self::assertSame(1, $this->statementsWith($browser, 'habit AS MATERIALIZED ('), 'the archived ones come in the same statement');

        $card = $browser->request('GET', (string) $anna->attr('href'), server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertStringContainsString('with Anna Lineup', $card->filter('[data-testid="estimate-card-line-up"]')->text());
        self::assertStringNotContainsString('Not puzzled together yet', $card->text());

        // The list opened from that card has it, ticked, while it is the one shown
        $url = (string) $card->filter('[data-testid="estimate-card-line-up"]')->attr('data-line-up-sheet-url-value');
        $shown = $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'line-up-chooser'])->filter('[data-testid="line-up-row"]');
        self::assertCount(1, $shown);
        self::assertSame('true', $shown->attr('aria-current'));

        // Its code in the address is the same pair
        $card = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=pair&with=' . $annaCode, server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertStringContainsString('team=' . $annaPair, (string) $card->filter('[data-testid="estimate-card-line-up"]')->attr('data-line-up-sheet-url-value'));
    }

    public function testAnArchivedPairWithABlockIsNotFoundAgain(): void
    {
        foreach ([true, false] as $viewerBlocks) {
            $browser = $this->browser(self::MEMBER);
            $other = $this->seedPlayer('Canary Archived ' . ($viewerBlocks ? 'A' : 'B'));
            $this->seedBaseline($other, 500, 3000);
            $pair = $this->seedTeam([self::MEMBER, $other]);
            $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_03, 2400, TestClock::now()->modify('-2 days'), teamId: $pair);
            $this->archive($pair, self::MEMBER);
            $viewerBlocks ? $this->seedBlock(self::MEMBER, $other) : $this->seedBlock($other, self::MEMBER);

            foreach (
                [
                '/estimate-card?tab=pair&team=' . $pair => 'estimate-card',
                '/estimate-card?tab=pair&with=' . strtoupper($this->codeOf($other)) => 'estimate-card',
                '/line-ups?kind=pair&team=' . $pair => 'line-up-chooser',
                '/line-ups?kind=pair&people=1' => 'line-up-chooser',
                ] as $path => $frame
            ) {
                $browser->request('GET', '/en/puzzle/' . self::PUZZLE . $path, server: ['HTTP_TURBO_FRAME' => $frame]);
                self::assertResponseIsSuccessful($path);
                self::assertStringNotContainsString('Canary Archived', (string) $browser->getResponse()->getContent(), $path);
            }
        }
    }

    public function testChoosePeopleOnTheTeamTabMakesOneTeamOfTheTickedPeople(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();
        $annaCode = strtoupper($this->codeOf($this->playerNamed('Anna Lineup')));
        $tomCode = strtoupper($this->codeOf($this->playerNamed('Tom Lineup')));

        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=team&people=1', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        $form = $frame->filter('[data-testid="line-up-people-team"]');
        self::assertCount(1, $form);
        self::assertSame('estimate-card', $form->attr('data-turbo-frame'));
        self::assertContains($tomCode, $form->filter('input[type="checkbox"]')->each(static fn (Crawler $box): string => (string) $box->attr('value')), 'codes, never player ids');
        self::assertCount(1, $form->filter('input[type="hidden"][name="with"]'), 'the ticked codes travel as one value');
        self::assertCount(1, $form->filter('.lu-people__footer [data-testid="line-up-people-submit"]'), 'the button sits in the footer that stays at the bottom');
        self::assertSame('Tick at least 2 people', trim($form->filter('[data-testid="line-up-people-submit"]')->text()));

        $card = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=team&with=' . $annaCode . ',' . $tomCode, server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertStringContainsString('with Anna Lineup, Tom Lineup', $card->filter('[data-testid="estimate-card-line-up"]')->text());
        self::assertStringStartsWith('For your team', $card->filter('[data-testid="estimate-card-line-up-title"]')->text());

        // Apps: the form leaves the sheet's frame and visits the page below
        $sheet = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=team&people=1', server: ['HTTP_USER_AGENT' => self::IOS_UA]);
        $form = $sheet->filter('[data-testid="line-up-people-team"]');
        self::assertSame('_top', $form->attr('data-turbo-frame'));
        self::assertCount(1, $sheet->filter('[data-testid="line-up-people-back"].web-back'), 'a page of its own: the apps have their own way back');
        self::assertCount(1, $form->filter('input[type="hidden"][name="estimates_with"]'));
        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '?estimates=team&estimates_with=' . $annaCode . ',' . $tomCode, server: ['HTTP_USER_AGENT' => self::IOS_UA]);
        self::assertStringContainsString('with Anna Lineup, Tom Lineup', $page->filter('[data-testid="estimate-card-line-up"]')->text());
    }

    public function testEstimatesForSwitchesTheListsForTheSameNumberOfStatements(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$pair] = $this->seedLineUps();
        $list = '/en/wish-list/' . self::MEMBER;
        // The first request of a session does more (the session itself, …)
        $browser->request('GET', $list);

        $this->startCountingQueries($browser);
        $solo = $browser->request('GET', $list);
        $soloCount = $this->queryCount($browser);
        $soloLines = $solo->filter('[data-testid="estimate-line"]')->count();
        self::assertGreaterThan(0, $soloLines, 'No canary: the wishlist shows no estimates.');
        self::assertSame(0, $this->statementsWith($browser, self::FAKE));
        self::assertCount(1, $solo->filter('[data-testid="estimates-for-control"]'));
        self::assertStringContainsString('Estimates for: You', $solo->filter('[data-testid="estimates-for-control"]')->text());

        // Choose the pair in "Estimates for" (the frame the control opens)
        $frame = $browser->request('GET', '/en/estimates-for?return=' . rawurlencode($list), server: ['HTTP_TURBO_FRAME' => 'estimates-for']);
        self::assertResponseIsSuccessful();
        self::assertSame('true', $frame->filter('[data-testid="estimates-for-solo"]')->attr('aria-current'));
        $form = $frame->filter('form.lu-row-form')->reduce(static fn (Crawler $form): bool => $form->filter('input[name="team"]')->attr('value') === $pair);
        self::assertCount(1, $form);
        $browser->request('POST', (string) $form->attr('action'), [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'team' => $pair,
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh" method="morph" scroll="preserve">', (string) $browser->getResponse()->getContent());
        self::assertSame($pair, $this->connection()->fetchOne('SELECT estimates_line_up_team_id FROM player WHERE id = :id', ['id' => self::MEMBER]));

        $this->startCountingQueries($browser);
        $page = $browser->request('GET', $list);
        $lines = $page->filter('[data-testid="estimate-line"]');
        self::assertGreaterThanOrEqual($soloLines, $lines->count());
        $lines->each(static function (Crawler $line): void {
            self::assertSame('line-up', $line->attr('data-basis'));
            self::assertCount(1, $line->filter('.est-line__icon--line-up'), 'the two-people icon');
            self::assertStringContainsString('Anna Lineup', (string) $line->attr('data-estimate-sheet-name-value'));
        });
        self::assertSame(1, $this->statementsWith($browser, self::FAKE), 'the line-up statement');
        self::assertSame(0, $this->statementsWith($browser, 'listed AS ('), 'REPLACES the solo statement - never both');
        self::assertSame($soloCount, $this->queryCount($browser), 'the list costs the same statements as with Solo');
        self::assertStringContainsString('Estimates for: You + Anna Lineup', $page->filter('[data-testid="estimates-for-control"]')->text());

        // A team that is not the viewer's changes nothing
        $foreign = $this->seedTeam([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        $browser->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value'), 'team' => $foreign]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($pair, $this->connection()->fetchOne('SELECT estimates_line_up_team_id FROM player WHERE id = :id', ['id' => self::MEMBER]));

        // A native sheet's choice reloads the list below
        $browser->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value'), 'team' => '', 'in_sheet' => '1'], server: ['HTTP_USER_AGENT' => self::IOS_UA]);
        self::assertResponseRedirects('/refresh_historical_location', 303);
        self::assertNull($this->connection()->fetchOne('SELECT estimates_line_up_team_id FROM player WHERE id = :id', ['id' => self::MEMBER]));
    }

    /**
     * More line-ups than the 8 rows: the last row opens all of them in the same place, each found by the people in it, without
     * times - also when a puzzle's row opened it. On the web a frame, in the apps the native sheet's own page.
     */
    public function testEveryPairAndTeamCanBeReachedFromEstimatesFor(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps(withSecondPair: true); // 3
        $frame = ['HTTP_TURBO_FRAME' => 'estimates-for'];
        $url = '/en/estimates-for?puzzle=' . self::PUZZLE . '&return=' . rawurlencode('/en/wish-list/' . self::MEMBER);

        foreach (range(1, 5) as $i) {
            $this->seedTeam([self::MEMBER], ["Guest {$i}"], "Crew {$i}");
        }

        // 8: all in sight, no row for more
        $page = $browser->request('GET', $url, server: $frame);
        self::assertCount(8, $page->filter('[data-testid="estimates-for-row"]'));
        self::assertCount(0, $page->filter('[data-testid="estimates-for-show-all"]'));

        // 9: the ninth, not a row that only leads to it
        $last = $this->seedTeam([self::MEMBER], ['Zoë'], 'Zebra crew');
        $page = $browser->request('GET', $url, server: $frame);
        self::assertCount(9, $page->filter('[data-testid="estimates-for-row"]'));
        self::assertCount(0, $page->filter('[data-testid="estimates-for-show-all"]'));

        $this->seedTeam([self::MEMBER], ['Guest 6'], 'Crew 6');
        $page = $browser->request('GET', $url, server: $frame);
        self::assertCount(8, $page->filter('[data-testid="estimates-for-row"]'));
        $more = $page->filter('[data-testid="estimates-for-show-all"]');
        self::assertSame("Show all your pairs and teams\u{a0}(10)", trim($more->text()));

        $this->fake($browser)->calls = [];
        $all = $browser->request('GET', (string) $more->attr('href'), server: $frame);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->fake($browser)->calls, 'no times for all of them');
        self::assertCount(0, $all->filter('.lu-row__time'));
        self::assertCount(10, $all->filter('[data-testid="estimates-for-row"]'));
        self::assertCount(1, $all->filter('[data-testid="estimates-for-solo"]'));
        self::assertCount(0, $all->filter('[data-testid="estimates-for-show-all"]'));
        self::assertCount(1, $all->filter('[data-testid="estimates-for-all"][data-line-up-people-to-top-value="true"]'), 'from the last row to the top of the new list');
        self::assertCount(1, $all->filter('[data-testid="estimates-for-filter"]'));

        $names = $all->filter('li[data-line-up-people-target="row"]')->each(static fn (Crawler $row): string => trim((string) $row->attr('data-name')));
        self::assertCount(11, $names);
        self::assertSame('', $names[0], '"Just me" is nobody to look for');
        self::assertContains('Zebra crew Zoë', $names, 'a team with a name is found by its people too');
        self::assertSame('Zoë ·', trim($all->filter('li[data-name="Zebra crew Zoë"] .lu-row__members')->text()), 'and says so while somebody is looked for');
        self::assertCount(0, $all->filter('li[data-name="Anna Lineup Tom Lineup Grandma"] .lu-row__members'), 'its name is its people');
        self::assertContains('Anna Lineup Tom Lineup Grandma', $names);

        $back = $all->filter('[data-testid="estimates-for-back"]');
        self::assertStringNotContainsString('web-back', (string) $back->attr('class'));
        self::assertCount(8, $browser->request('GET', (string) $back->attr('href'), server: $frame)->filter('[data-testid="estimates-for-row"] .lu-row__time'), 'back with the times');

        // The section of the estimate sheet under a tapped line: the same, in its own frame
        $section = $browser->request('GET', (string) $more->attr('href'), server: ['HTTP_TURBO_FRAME' => 'estimate-sheet-choices']);
        self::assertCount(10, $section->filter('turbo-frame#estimate-sheet-choices [data-testid="estimates-for-row"]'));

        // In the apps the swap stays in the sheet's own page; choosing leaves the frame and closes the sheet
        foreach ([self::IOS_UA, self::ANDROID_UA] as $app) {
            $sheet = $browser->request('GET', (string) $more->attr('href'), server: [...$frame, 'HTTP_USER_AGENT' => $app]);
            self::assertCount(1, $sheet->filter('.lu-chooser--page turbo-frame#estimates-for'));
            self::assertCount(11, $sheet->filter('turbo-frame#estimates-for form[data-turbo-frame="_top"] input[name="in_sheet"]'));
            // Opened on its own the app has its own way back
            $opened = $browser->request('GET', (string) $more->attr('href'), server: ['HTTP_USER_AGENT' => $app]);
            self::assertStringContainsString('web-back', (string) $opened->filter('[data-testid="estimates-for-back"]')->attr('class'));
            self::assertCount(0, $opened->filter('[data-line-up-people-to-top-value]'));
        }

        // One from further down is chosen: it joins the 8 right under "Just me", and the row still says how many there are
        $form = $all->filter('form.lu-row-form')->reduce(static fn (Crawler $form): bool => $form->filter('input[name="team"]')->attr('value') === $last);
        $browser->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value'), 'team' => $last]);
        self::assertSame($last, $this->connection()->fetchOne('SELECT estimates_line_up_team_id FROM player WHERE id = :id', ['id' => self::MEMBER]));
        $page = $browser->request('GET', $url, server: $frame);
        self::assertSame(['', $last], array_slice($page->filter('form.lu-row-form input[name="team"]')->each(static fn (Crawler $team): string => (string) $team->attr('value')), 0, 2));
        self::assertSame('true', $page->filter('input[name="team"][value="' . $last . '"] ~ button')->attr('aria-current'));
        self::assertCount(1, $page->filter('[aria-current="true"]'));
        self::assertCount(9, $page->filter('[data-testid="estimates-for-row"]'));
        self::assertSame("Show all your pairs and teams\u{a0}(10)", trim($page->filter('[data-testid="estimates-for-show-all"]')->text()));
    }

    /**
     * "Choose people…" of "Estimates for": people ticked there who have never solved together are whose times every list,
     * the puzzle's card and the Picker show - for the statements Solo costs - and nobody's page but the viewer's changes
     */
    public function testPeopleChosenInEstimatesForDriveEveryListTheCardAndThePicker(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$annaPair] = $this->seedLineUps();
        $tom = $this->playerNamed('Tom Lineup');
        $tomCode = strtoupper($this->codeOf($tom));
        $annaCode = strtoupper($this->codeOf($this->playerNamed('Anna Lineup')));
        $list = '/en/wish-list/' . self::MEMBER;
        $frame = ['HTTP_TURBO_FRAME' => 'estimates-for'];
        $url = '/en/estimates-for?return=' . rawurlencode($list);
        $browser->request('GET', $list);
        $this->startCountingQueries($browser);
        $browser->request('GET', $list);
        $soloCount = $this->queryCount($browser);

        // Second, after "Just me"
        $sheet = $browser->request('GET', $url, server: $frame);
        self::assertSame(['estimates-for-solo', 'estimates-for-choose-people', 'estimates-for-row'], array_slice($sheet->filter('[data-testid="estimates-for-rows"] .lu-row')->each(static fn (Crawler $row): string => (string) $row->attr('data-testid')), 0, 3));
        $people = $browser->request('GET', (string) $sheet->filter('[data-testid="estimates-for-choose-people"]')->attr('href'), server: $frame);
        self::assertResponseIsSuccessful();
        self::assertSame('Choose people', $people->filter('[data-line-up-sheet-title]')->text());
        self::assertSame('1', $people->filter('[data-testid="estimates-for-people"]')->attr('data-line-up-people-min-value'));
        self::assertContains($tomCode, $people->filter('input[type="checkbox"]')->each(static fn (Crawler $box): string => (string) $box->attr('value')));
        self::assertCount(0, $people->filter('input[checked]'));
        self::assertStringNotContainsString($tom, $people->html(), 'codes, never ids');
        self::assertStringNotContainsString('Grandma', $people->text(), 'guests are never offered');
        self::assertCount(0, $people->filter('[data-sheet-step-back]'), 'Android\'s alone');

        // Back names the row that was tapped, it comes into sight again
        $back = $browser->request('GET', (string) $people->filter('[data-testid="estimates-for-back"]')->attr('href'), server: $frame);
        self::assertCount(1, $back->filter('.lu-step[data-line-up-people-into-sight-value="true"] [data-testid="estimates-for-choose-people"]'));
        self::assertCount(1, $back->filter('[data-line-up-people-into-sight-value]'));

        $form = $people->filter('[data-testid="estimates-for-people-form"]');
        $post = function (string $codes, array $more = [], array $server = []) use ($browser, $form): void {
            $browser->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value'), 'with' => $codes, ...$more], server: $server);
        };
        $stored = fn (): mixed => $this->connection()->fetchOne("SELECT estimates_line_up_people -> 'player_ids' ->> 0 FROM player WHERE id = :id", ['id' => self::MEMBER]);

        $post($tomCode);
        self::assertResponseRedirects($list, 303);
        self::assertSame($tom, $stored());

        $this->startCountingQueries($browser);
        $page = $browser->request('GET', $list);
        $lines = $page->filter('[data-testid="estimate-line"]');
        self::assertGreaterThan(0, $lines->count());
        $lines->each(static function (Crawler $line): void {
            self::assertSame('line-up', $line->attr('data-basis'));
            self::assertStringContainsString('Tom Lineup', (string) $line->attr('data-estimate-sheet-name-value'));
        });
        self::assertSame($soloCount, $this->queryCount($browser), 'the list costs the same statements as with Solo');
        self::assertStringContainsString('Estimates for: You + Tom Lineup', $page->filter('[data-testid="estimates-for-control"]')->text());

        // The sheet: the one row ticked, no pair of theirs, posts the codes again; the tick list opens with it
        $sheet = $browser->request('GET', $url, server: $frame);
        $current = $sheet->filter('[aria-current="true"]');
        self::assertCount(1, $current);
        self::assertStringContainsString('with Tom Lineup', $current->text());
        self::assertStringContainsString('Not puzzled together yet', $current->text());
        self::assertSame($tomCode, $current->ancestors()->filter('form')->first()->filter('input[name="with"]')->attr('value'));
        $people = $browser->request('GET', '/en/estimates-for?people=1', server: $frame);
        self::assertSame([$tomCode], $people->filter('input[checked]')->each(static fn (Crawler $box): string => (string) $box->attr('value')));

        // The puzzle's card opens on them, the Picker counts with them and has them in its menu
        $card = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertSame('pair', $card->filter('[data-testid="estimate-card"]')->attr('data-tab'));
        self::assertStringContainsString('with Tom Lineup', $card->filter('[data-testid="estimate-card-line-up"]')->text());
        $picker = '/en/what-to-solve-next?seed=6c6c6c6c&pieces=500';
        $solving = $browser->request('GET', $picker)->filter('[data-testid="picker-solving"]');
        self::assertStringContainsString("Who's solving? You + Tom Lineup", $solving->text());
        self::assertCount(1, $solving->filter('[aria-current="page"]'));
        $menu = $browser->request('GET', $picker . '&solving=solo')->filter('[data-testid="picker-solving"] a.lu-row')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Tom Lineup'));
        self::assertStringContainsString("Who's solving? You + Tom Lineup", $browser->request('GET', (string) $menu->first()->attr('href'))->filter('[data-testid="picker-solving"]')->text(), 'from Solo back to them');

        // On a collection whose times these are is said next to "Display"
        $page = $browser->request('GET', '/en/puzzle-collection/' . self::MEMBER);
        self::assertStringContainsString('Estimates for: You + Tom Lineup', $page->filter('.collection-links-row .filter-pill[data-testid="estimates-for-control"]')->text());

        // Tom's own pages know nothing of it
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM puzzling_team team INNER JOIN puzzling_team_member member ON member.team_id = team.id WHERE member.player_id = :id AND team.size = 2', ['id' => $tom]));

        // Somebody who is not on offer changes nothing; the same people as a pair of theirs are that pair
        $post('NOBODY99');
        self::assertResponseStatusCodeSame(303);
        self::assertSame($tom, $stored());
        $post($annaCode, ['in_sheet' => '1'], ['HTTP_USER_AGENT' => self::ANDROID_UA]);
        self::assertResponseRedirects('/refresh_historical_location', 303);
        self::assertNull($stored());
        self::assertSame($annaPair, $this->connection()->fetchOne('SELECT estimates_line_up_team_id FROM player WHERE id = :id', ['id' => self::MEMBER]));
    }

    /**
     * People who have never solved together, with the real forward path: the list says the same range for a puzzle as the
     * puzzle's own page, for a pair and for a team of three
     */
    public function testPeopleWhoNeverSolvedTogetherGetTheSameTimeOnAListAsOnThePuzzlesPage(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();
        $this->fitGroupModelWithWindows($browser);
        $browser->disableReboot();
        $this->fake($browser)->real = true;
        $tom = $this->playerNamed('Tom Lineup');
        $eva = $this->seedPlayer('Eva Lineup');
        $this->seedBaseline($eva, 500, 3000);

        foreach ([[$tom], [$tom, $eva]] as $players) {
            $people = EstimatesLineUpPeople::of(self::MEMBER, $players);
            self::assertNotNull($people);
            $this->connection()->executeStatement('UPDATE player SET estimates_line_up_people = :people WHERE id = :id', ['people' => json_encode($people->toStored()), 'id' => self::MEMBER]);

            $onList = $browser->request('GET', '/en/wish-list/' . self::MEMBER)->filter('[data-testid="estimate-line"][data-basis="line-up"]')->each(static fn (Crawler $line): array => [
                (string) $line->closest('.puzzle-row')?->filter('a.puzzle-row-name')->attr('href'),
                // A rough one ends with "?" here, the page says it in words
                rtrim($line->filter('.est-line__time')->text(), '?'),
            ]);
            self::assertNotSame([], $onList, 'an estimate although they have no result together');

            foreach ($onList as [$puzzle, $range]) {
                $card = $browser->request('GET', $puzzle)->filter('[data-testid="estimate-card"]');
                self::assertSame(count($players) === 1 ? 'pair' : 'team', $card->attr('data-tab'));
                self::assertMatchesRegularExpression(self::RANGE, $range);
                self::assertSame($range, $card->filter('.range-bar__range')->text(), $puzzle);
            }
        }
    }

    public function testSomebodyWithNobodyToChooseIsToldSo(): void
    {
        $browser = $this->browser(self::MEMBER);
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM player_baseline WHERE player_id <> :id', ['id' => self::MEMBER]);

        $people = $browser->request('GET', '/en/estimates-for?people=1', server: ['HTTP_TURBO_FRAME' => 'estimates-for'])->filter('[data-testid="estimates-for-people"]');
        self::assertSame('Nobody to choose yet. People show up here once they have times of their own.', $people->filter('.lu-people__none')->text());
        self::assertCount(0, $people->filter('form, input'));
    }

    public function testChoosePeopleSwapsInsideTheAppsSheetAndAndroidsBackLeadsToTheListFirst(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();

        foreach ([self::IOS_UA => 0, self::ANDROID_UA => 1] as $app => $steps) {
            foreach (['/en/estimates-for?people=1', '/en/estimates-for?all=1', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=team&people=1'] as $url) {
                $id = str_contains($url, 'line-ups') ? 'line-up-chooser' : 'estimates-for';
                $step = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $app, 'HTTP_TURBO_FRAME' => $id]);
                self::assertResponseIsSuccessful();
                self::assertCount(1, $step->filter(".lu-chooser--page turbo-frame#{$id} .lu-people__back:not(.web-back)"), $url);
                self::assertCount($steps, $step->filter('a[data-sheet-step-back]'), $url);

                // Opened on its own there is no list to go back to
                $opened = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $app]);
                self::assertCount(0, $opened->filter('[data-sheet-step-back]'), $url);
            }

            $form = $browser->request('GET', '/en/estimates-for?people=1', server: ['HTTP_USER_AGENT' => $app, 'HTTP_TURBO_FRAME' => 'estimates-for'])->filter('[data-testid="estimates-for-people-form"]');
            self::assertSame('_top', $form->attr('data-turbo-frame'));
            self::assertCount(1, $form->filter('input[name="in_sheet"]'));
        }
    }

    public function testTheCollectionsDisplayMenuAndTheOtherListsCarryTheControl(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();

        foreach (['/en/puzzle-collection/' . self::MEMBER, '/en/unsolved-puzzles/' . self::MEMBER, '/en/wish-list/' . self::MEMBER] as $url) {
            $page = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $page->filter('[data-testid="estimates-for-control"]'), $url);

            // Where the list has a search: one that finds nothing takes the control away with the rows (nothing-here.md)
            if ($page->filter('.filter-place')->count() > 0) {
                self::assertCount(1, $page->filter('[data-collection-filter-target="aboveRows"] [data-testid="estimates-for-control"]'), $url);
            }
        }

        // In the apps the control opens the native sheet
        $page = $browser->request('GET', '/en/wish-list/' . self::MEMBER, server: ['HTTP_USER_AGENT' => self::ANDROID_UA]);
        $control = $page->filter('a[data-testid="estimates-for-control"]');
        self::assertCount(1, $control);
        self::assertStringStartsWith('/en/estimates-for?return=', (string) $control->attr('href'));
        $sheet = $browser->request('GET', (string) $control->attr('href'), server: ['HTTP_USER_AGENT' => self::ANDROID_UA]);
        self::assertCount(1, $sheet->filter('input[name="in_sheet"]')->first());
    }

    public function testThePickersWhosSolvingDrivesTheCards(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$pair] = $this->seedLineUps();
        $picker = '/en/what-to-solve-next?seed=6c6c6c6c&pieces=500';

        $page = $browser->request('GET', $picker . '&solving=' . $pair);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Who\'s solving? You + Anna Lineup', $page->filter('[data-testid="picker-solving"]')->text());
        $lines = $page->filter('.puzzle-picker-estimate [data-testid="estimate-line"]');
        self::assertGreaterThan(0, $lines->count(), 'No canary: the Picker shows no estimate.');
        self::assertSame('line-up', $lines->first()->attr('data-basis'));
        self::assertCount(0, $page->filter('[data-testid="picker-solving-budget-note"]'));

        // The time budget still runs on the solo prediction (GetPuzzlePickerSuggestions::budgetPredictionSql()) - said so
        $page = $browser->request('GET', $picker . '&predicted_max=600&solving=' . $pair);
        self::assertCount(1, $page->filter('[data-testid="picker-solving-budget-note"]'));

        // A name of their own is printed as they typed it, on the button and in its list
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE puzzling_team SET name = 'Night & Co' WHERE id = :id", ['id' => $pair]);
        $solving = $browser->request('GET', $picker . '&solving=' . $pair)->filter('[data-testid="picker-solving"]');
        self::assertStringContainsString('Night & Co', $solving->filter('button')->text());
        self::assertStringNotContainsString('&amp;', $solving->filter('button')->text());
        self::assertSame('Night & Co', trim($solving->filter('.action-list [aria-current] .lu-row__name')->text()));
        self::assertCount(1, $solving->filter('.action-list [aria-current] .lu-avatar'));
        self::assertCount(
            $solving->filter('.action-list a')->count(),
            $solving->filter('.action-list a[href*="solving="][href*="seed=6c6c6c6c"]'),
        );

        $page = $browser->request('GET', $picker . '&solving=solo');
        self::assertNotSame('line-up', $page->filter('.puzzle-picker-estimate [data-testid="estimate-line"]')->first()->attr('data-basis'));

        // A team id that is not the viewer's is solo
        $foreign = $this->seedTeam([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        $page = $browser->request('GET', $picker . '&solving=' . $foreign);
        self::assertNotSame('line-up', $page->filter('.puzzle-picker-estimate [data-testid="estimate-line"]')->first()->attr('data-basis'));
    }

    public function testAPrivatePartnerIsMaskedForStrangersAndNamedForTheFriend(): void
    {
        $browser = $this->browser(self::MEMBER);
        $private = $this->seedPlayer('Canary Lineup Private', private: true);
        $this->connection()->executeStatement("UPDATE player SET avatar = 'avatars/canary-lineup-private.jpg' WHERE id = :id", ['id' => $private]);
        $team = $this->seedTeam([self::MEMBER, $private]);

        foreach (range(1, 3) as $day) {
            $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_03, 2400, TestClock::now()->modify("-{$day} days"), teamId: $team);
        }

        $this->connection()->executeStatement('UPDATE player SET estimates_line_up_team_id = :team WHERE id = :id', ['team' => $team, 'id' => self::MEMBER]);

        $pages = [
            'puzzle page' => ['/en/puzzle/' . self::PUZZLE . '?estimates=pair&estimates_team=' . $team, []],
            'chooser' => ['/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair', ['HTTP_TURBO_FRAME' => 'line-up-chooser']],
            'chooser in the apps' => ['/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair', ['HTTP_USER_AGENT' => self::IOS_UA]],
            'estimates for' => ['/en/estimates-for?puzzle=' . self::PUZZLE, ['HTTP_TURBO_FRAME' => 'estimates-for']],
            'wishlist (setting)' => ['/en/wish-list/' . self::MEMBER, []],
            'picker' => ['/en/what-to-solve-next?seed=6c6c6c6c&pieces=500', []],
        ];

        foreach ($pages as $name => [$url, $server]) {
            $browser->request('GET', $url, server: $server);
            self::assertResponseIsSuccessful($name);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString('Canary Lineup Private', $content, "{$name}: a private partner's name for a stranger");
            self::assertStringNotContainsString($private, $content, "{$name}: a private partner's id");
            self::assertStringNotContainsString('canary-lineup-private', $content, "{$name}: a private partner's picture");
        }

        // The Picker's list has the pair, with the code in words and a face that tells nothing
        $row = $browser->request('GET', $pages['picker'][0])->filter('[data-testid="picker-solving"] .action-list a[href*="' . $team . '"]');
        self::assertCount(1, $row, 'No canary: the pair is not in the Picker\'s list.');
        self::assertCount(1, $row->filter('.lu-avatar--masked'));
        self::assertSame('', trim($row->filter('.lu-avatar--masked')->text()), 'no letter');
        self::assertCount(0, $row->filter('.lu-avatar--masked .fi'), 'no flag');
        self::assertCount(1, $row->filter('.lu-avatar--masked svg'), 'the hat and glasses');
        self::assertStringContainsString('with #', $row->filter('.lu-row__name')->text());

        // Without a photo the face would be the flag of the country - not theirs
        $this->connection()->executeStatement("UPDATE player SET avatar = NULL, country = 'is' WHERE id = :id", ['id' => $private]);

        foreach ($pages as $name => [$url, $server]) {
            $faces = $browser->request('GET', $url, server: $server)->filter('.lu-avatar, [data-testid="estimate-line"]');
            self::assertCount(0, $faces->filter('.fi-is'), "{$name}: a private partner's country");
        }

        // The friend - on her allow list
        $this->seedAllowList($private, self::MEMBER);

        foreach (['puzzle page', 'chooser', 'estimates for', 'wishlist (setting)', 'picker'] as $name) {
            [$url, $server] = $pages[$name];
            $browser->request('GET', $url, server: $server);
            self::assertStringContainsString('Canary Lineup Private', (string) $browser->getResponse()->getContent(), "{$name}: the friend sees the name");
        }

        self::assertGreaterThan(0, $browser->getCrawler()->filter('.lu-avatar--player .fi-is')->count(), 'No canary: the friend sees no flag in the Picker\'s list.');
        $this->connection()->executeStatement("UPDATE player SET avatar = 'avatars/canary-lineup-private.jpg' WHERE id = :id", ['id' => $private]);
        $browser->request('GET', $pages['picker'][0]);
        self::assertStringContainsString('canary-lineup-private', (string) $browser->getResponse()->getContent(), 'No canary: the friend sees no picture in the Picker\'s list.');
    }

    public function testAPlayerBlockedEitherWayIsNeverALineUp(): void
    {
        $browser = $this->browser(self::MEMBER);
        [$pair] = $this->seedLineUps();

        foreach (['viewer blocks' => true, 'blocks the viewer' => false] as $case => $viewerBlocks) {
            $other = $this->seedPlayer('Canary Lineup Blocked ' . ($viewerBlocks ? 'A' : 'B'));
            $this->seedBaseline($other, 500, 3000);
            $team = $this->seedTeam([self::MEMBER, $other]);

            foreach (range(1, 20) as $day) {
                $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_03, 2400, TestClock::now()->modify("-{$day} hours"), teamId: $team);
            }

            // Stored before the block
            $this->connection()->executeStatement('UPDATE player SET estimates_line_up_team_id = :team WHERE id = :id', ['team' => $team, 'id' => self::MEMBER]);
            $viewerBlocks ? $this->seedBlock(self::MEMBER, $other) : $this->seedBlock($other, self::MEMBER);

            foreach (
                [
                '/en/puzzle/' . self::PUZZLE . '?estimates=pair&estimates_team=' . $team => [],
                '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair' => ['HTTP_TURBO_FRAME' => 'line-up-chooser'],
                '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair&people=1' => ['HTTP_TURBO_FRAME' => 'line-up-chooser'],
                '/en/estimates-for' => ['HTTP_TURBO_FRAME' => 'estimates-for'],
                '/en/wish-list/' . self::MEMBER => [],
                '/en/what-to-solve-next?seed=6c6c6c6c&pieces=500' => [],
                ] as $url => $server
            ) {
                $browser->request('GET', $url, server: $server);
                self::assertResponseIsSuccessful("{$case}: {$url}");
                $content = (string) $browser->getResponse()->getContent();
                self::assertStringNotContainsString('Canary Lineup Blocked', $content, "{$case}: {$url}");
                self::assertStringNotContainsString($other, $content, "{$case}: {$url}");
                if (!str_contains($url, $team)) {
                    self::assertStringNotContainsString($team, $content, "{$case}: {$url} - not even the team");
                }
            }

            // The stored team falls back to Solo on the lists
            $page = $browser->request('GET', '/en/wish-list/' . self::MEMBER);
            self::assertCount(0, $page->filter('[data-testid="estimate-line"][data-basis="line-up"]'), $case);
        }

        // The pair with Anna stays
        $picker = $browser->request('GET', '/en/what-to-solve-next?seed=6c6c6c6c&pieces=500');
        self::assertCount(1, $picker->filter('[data-testid="picker-solving"] .action-list a[href*="' . $pair . '"]'));
        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        self::assertStringContainsString($pair, $frame->filter('[data-testid="line-up-row"]')->eq(0)->attr('href') ?? '');
    }

    /**
     * The member's line-ups: a pair with Anna (12 results in the last 10 days - D3 opens Pair), a team with Anna, Tom and a
     * guest (2 results two months ago - rough), optionally an older pair with Tom; Anna and Tom have a solo pace.
     *
     * @return array{0: string, 1: string, 2: null|string}
     */
    private function seedLineUps(bool $withSecondPair = false): array
    {
        $now = TestClock::now();
        $anna = $this->seedPlayer('Anna Lineup');
        $tom = $this->seedPlayer('Tom Lineup');
        $this->seedBaseline($anna, 500, 3200);
        $this->seedBaseline($tom, 500, 3600);

        $pair = $this->seedTeam([self::MEMBER, $anna]);

        foreach (range(1, 12) as $i) {
            $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_01, 2400 + $i * 10, $now->modify("-{$i} hours"), teamId: $pair);
        }

        $team = $this->seedTeam([self::MEMBER, $anna, $tom], ['Grandma']);
        $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_03, 1800, $now->modify('-60 days'), teamId: $team);
        $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_04, 1900, $now->modify('-61 days'), teamId: $team);

        $tomPair = null;

        if ($withSecondPair) {
            $tomPair = $this->seedTeam([self::MEMBER, $tom]);
            $this->seedTime(self::MEMBER, PuzzleFixture::PUZZLE_500_03, 2000, $now->modify('-90 days'), teamId: $tomPair);
        }

        return [$pair, $team, $tomPair];
    }

    /**
     * A real fit; the fixtures are too few for its windows, so those are given
     */
    private function fitGroupModelWithWindows(KernelBrowser $browser): void
    {
        $this->fitPredictionModel();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new FitGroupPredictionModel());
        $this->connection()->executeStatement(
            "UPDATE group_prediction_fit SET parameters = jsonb_set(jsonb_set(jsonb_set(parameters, '{quantiles}', '{\"all\": [-0.4, -0.15, 0.15, 0.4]}'), '{mean_absolute_z}', '{\"all\": 0.1}'), '{scale_bands}', '[]') WHERE model_version = :v",
            ['v' => GroupPredictionModel::MODEL_VERSION],
        );
    }

    private function archive(string $teamId, string $playerId): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO puzzling_team_archive (id, team_id, player_id, archived_at) VALUES (:id, :team, :player, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'player' => $playerId],
        );
    }

    private function browser(string $player): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    /**
     * @return list<null|string>
     */
    private function openTimes(Crawler $page): array
    {
        return $page->filter('.puzzle-category-types .active')->each(static fn (Crawler $tab): null|string => $tab->attr('data-live-category-param'));
    }

    private function tabOf(KernelBrowser $browser, string $url): null|string
    {
        $page = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $page->filter('[data-testid="estimate-card"]')->attr('data-tab');
    }

    /**
     * Taps a tab of the rendered card, as the browser does: its form, answered by the card's frame
     */
    private function chooseTab(KernelBrowser $browser, string $tab): null|string
    {
        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        $form = $page->filter('[data-testid="estimate-card-tab-' . $tab . '"]')->form();
        $browser->submit($form, [], ['HTTP_TURBO_FRAME' => 'estimate-card', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(303);

        return $browser->followRedirect()->filter('turbo-frame#estimate-card [data-testid="estimate-card"]')->attr('data-tab');
    }

    private function puzzleLinkOf(KernelBrowser $browser, string $timeId): string
    {
        $page = $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseIsSuccessful();

        return (string) $page->filter('.pr-puzzle-name a')->attr('href');
    }

    private function fake(KernelBrowser $browser): FakeLineUpEstimateSource
    {
        $fake = $browser->getContainer()->get(FakeLineUpEstimateSource::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(FakeLineUpEstimateSource::class, $fake);

        return $fake;
    }

    private function statementsWith(KernelBrowser $browser, string $marker): int
    {
        return count(array_filter($this->executedSql($browser), static fn (string $statement): bool => str_contains($statement, $marker)));
    }

    private function playerNamed(string $name): string
    {
        $id = $this->connection()->fetchOne('SELECT id FROM player WHERE name = :name ORDER BY registered_at DESC LIMIT 1', ['name' => $name]);
        self::assertIsString($id);

        return $id;
    }

    private function codeOf(string $playerId): string
    {
        $code = $this->connection()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($code);

        return $code;
    }

    private function connection(): Connection
    {
        if (self::$booted === false) {
            self::bootKernel();
        }

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
