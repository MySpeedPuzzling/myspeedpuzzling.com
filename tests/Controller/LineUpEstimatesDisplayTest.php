<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\FitGroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\FitsThePredictionModel;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\FakeLineUpEstimateSource;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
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
    use QueryCountAssertions;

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
        self::assertSame(0, $this->statementsWith($browser, 'habit AS ('), 'no line-ups read for a guest');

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
        self::assertCount(1, $page->filter('[data-testid="estimate-card-opted-out"]'));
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
        self::assertStringContainsString('for you two', $card->filter('[data-testid="estimate-card-line-up-time"]')->text());
        self::assertStringContainsString('≈', $card->filter('[data-testid="estimate-card-line-up-time"]')->text());
        self::assertStringContainsString('half of solves land inside', $card->filter('[data-testid="estimate-card-line-up-likely"]')->text(), 'a measured estimate keeps the 50 % window');
        self::assertStringContainsString('8 in 10 solves', $card->filter('[data-testid="estimate-card-line-up-range80"]')->text());
        self::assertStringStartsWith('Alone ≈', trim($card->filter('[data-testid="estimate-card-alone"]')->text()));
        self::assertStringNotContainsString('est-card--estimated', (string) $card->attr('class'));
        self::assertCount(1, $page->filter('[data-testid="line-up-sheet"]'), 'the web sheet, once per page');
        self::assertSame(1, $this->statementsWith($browser, self::FAKE), 'one estimate statement for the shown line-up');
        self::assertSame(1, $this->statementsWith($browser, 'habit AS ('), 'one statement for the line-ups');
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

        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        $pairTab = $this->queryCount($browser);

        self::assertSame($withoutLineUps + 1, $soloTab, "the line-ups: {$withoutLineUps} → {$soloTab}");
        self::assertSame($soloTab + 1, $pairTab, "the pair's estimate: {$soloTab} → {$pairTab}");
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
        $this->fitPredictionModel();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new FitGroupPredictionModel());
        $this->connection()->executeStatement(
            "UPDATE group_prediction_fit SET parameters = jsonb_set(jsonb_set(jsonb_set(parameters, '{quantiles}', '{\"all\": [-0.4, -0.15, 0.15, 0.4]}'), '{mean_absolute_z}', '{\"all\": 0.1}'), '{scale_bands}', '[]') WHERE model_version = :v",
            ['v' => GroupPredictionModel::MODEL_VERSION],
        );
        $browser->disableReboot();
        $this->fake($browser)->real = true;

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        $card = $page->filter('[data-testid="estimate-card"]');
        self::assertSame('pair', $card->attr('data-tab'));
        self::assertCount(1, $card->filter('[data-testid="estimate-card-line-up"]'));
        self::assertCount(0, $card->filter('[data-testid="estimate-card-line-up-none"]'), 'a fit and a stored state: an estimate');
        self::assertMatchesRegularExpression('/\d/', $card->filter('[data-testid="estimate-card-line-up-time"]')->text());
        self::assertCount(1, $card->filter('[data-testid="estimate-card-line-up-range80"]'));
        $rough = $card->filter('[data-testid="estimate-card-line-up-rough"]')->count() > 0;
        self::assertCount($rough ? 0 : 1, $card->filter('[data-testid="estimate-card-line-up-likely"]'), 'the 50 % range only when not rough');

        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=pair', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        $rows = $frame->filter('[data-testid="line-up-row"]');
        self::assertCount(2, $rows);
        $rows->each(static function (Crawler $row): void {
            self::assertCount(0, $row->filter('.lu-row__no-time'), 'every row carries its time');
            self::assertStringContainsString('≈', $row->filter('.lu-row__time')->text());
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
        $this->fitPredictionModel();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new FitGroupPredictionModel());
        $this->connection()->executeStatement(
            "UPDATE group_prediction_fit SET parameters = jsonb_set(jsonb_set(jsonb_set(parameters, '{quantiles}', '{\"all\": [-0.4, -0.15, 0.15, 0.4]}'), '{mean_absolute_z}', '{\"all\": 0.1}'), '{scale_bands}', '[]') WHERE model_version = :v",
            ['v' => GroupPredictionModel::MODEL_VERSION],
        );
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
        self::assertStringContainsString('From your 14 results together.', $card->text());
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
        self::assertSame('generic', $roughCard->filter('[data-testid="estimate-card-line-up-rough"]')->attr('data-rough-reason'), 'a registered pair rough by the puzzle: the generic sentence, no guest named');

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
        $time = $card->filter('[data-testid="estimate-card-line-up-time"]');
        self::assertStringContainsString('for your team', $time->text());
        self::assertSame('?', trim($time->filter('.lu-rough-mark')->text()));
        self::assertStringContainsString('(estimated)', $time->text());
        // The team has a guest (Grandma): the rough sentence says why, by name, without a gendered pronoun
        $rough = $card->filter('[data-testid="estimate-card-line-up-rough"]');
        self::assertSame('guest', $rough->attr('data-rough-reason'));
        self::assertSame('A rough estimate · Grandma is a guest, so we have no solo times for them yet. It gets sharper with every result you add together.', trim($rough->text()));
        // STATUS.md "Gate verdict": v2's 50 % window misses badly on the rough slices - only the 80 % range, no certainty
        self::assertCount(0, $card->filter('[data-testid="estimate-card-line-up-likely"]'));
        self::assertStringNotContainsString('half of solves land inside', $card->text());
        self::assertStringNotContainsString('Likely', $card->text());
        self::assertSame('8 in 10 solves', substr(trim($card->filter('[data-testid="estimate-card-line-up-range80"]')->text()), 0, 14));
        self::assertStringNotContainsString('·', $card->filter('[data-testid="estimate-card-line-up-range80"]')->text(), 'no certainty after the range');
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

        // The team is rough (a guest): a list line's sheet gets no 50 % window and no certainty either
        $wishlist = $browser->request('GET', '/en/wish-list/' . self::MEMBER);
        $sheets = $wishlist->filter('[data-basis="line-up"][data-estimate-sheet-range80-value]');
        self::assertGreaterThan(0, $sheets->count());
        foreach ($sheets as $sheet) {
            self::assertInstanceOf(\DOMElement::class, $sheet);
            self::assertSame('', $sheet->getAttribute('data-estimate-sheet-likely-value'));
            self::assertSame('', $sheet->getAttribute('data-estimate-sheet-certainty-value'));
            self::assertNotSame('', $sheet->getAttribute('data-estimate-sheet-range80-value'));
            self::assertStringStartsWith('A rough estimate · Grandma is a guest', $sheet->getAttribute('data-estimate-sheet-basis-value'), 'the sheet says why, like the card');
        }

        // Unset (null - "Solo" and "never chosen" are the same value) = D3 again
        $this->connection()->executeStatement('UPDATE player SET estimates_line_up_team_id = NULL WHERE id = :id', ['id' => self::MEMBER]);
        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertSame('pair', $page->filter('[data-testid="estimate-card"]')->attr('data-tab'));
    }

    public function testTheSoloTabIsTheSoloCardWithoutALineUpEstimate(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();
        $this->startCountingQueries($browser);

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '?estimates=solo');

        $card = $page->filter('[data-testid="estimate-card"]');
        self::assertSame('solo', $card->attr('data-tab'));
        self::assertStringContainsString('for you', $card->filter('[data-testid="estimate-card-time"]')->text());
        self::assertSame(0, $this->statementsWith($browser, self::FAKE));
    }

    public function testATabWithoutLineUpsIsACalmEmptyState(): void
    {
        // PLAYER_ADMIN (member) has no pair or team
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $this->startCountingQueries($browser);

        $page = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertSame('solo', $page->filter('[data-testid="estimate-card"]')->attr('data-tab'));
        self::assertSame(0, $this->statementsWith($browser, 'habit AS ('), 'no line-ups to read - not one statement more');
        self::assertCount(1, $page->filter('#line-up-sheet'), 'the empty tab\'s "Choose people…" opens the sheet - it must be on the puzzle page');

        $frame = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/estimate-card?tab=pair', server: ['HTTP_TURBO_FRAME' => 'estimate-card']);
        self::assertCount(1, $frame->filter('[data-testid="estimate-card-line-up-empty"]'));
        self::assertStringContainsString('No pair yet', $frame->text());

        // Elsewhere a member without line-ups gets no sheet (nothing opens it - and the pages stay byte-identical)
        $wishlist = $browser->request('GET', '/en/wish-list/' . PlayerFixture::PLAYER_ADMIN);
        self::assertCount(0, $wishlist->filter('#line-up-sheet'));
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
            self::assertStringStartsWith('≈', trim($row->filter('.lu-row__time')->text()));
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
            self::assertStringStartsWith('≈', trim($row->filter('.lu-row__time')->text()), 'each pair has its own time');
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
        // Registered players only: the generic rough sentence, no guest named
        $rough = $card->filter('[data-testid="estimate-card-line-up-rough"]');
        self::assertSame('generic', $rough->attr('data-rough-reason'));
        self::assertSame('A rough estimate · not enough data on this line-up or puzzle yet', trim($rough->text()));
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
        $tomRow = $sheet->filter('[data-testid="line-up-row"]')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Tom Lineup'));
        self::assertSame('_top', $tomRow->attr('data-turbo-frame'));
        self::assertSame('replace', $tomRow->attr('data-turbo-action'));
        self::assertStringContainsString('estimates_with=' . $tomCode, (string) $tomRow->attr('href'));
        $page = $browser->request('GET', (string) $tomRow->attr('href'), server: ['HTTP_USER_AGENT' => self::IOS_UA]);
        self::assertStringContainsString('with Tom Lineup', $page->filter('[data-testid="estimate-card-line-up"]')->text());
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
        self::assertStringContainsString('for your team', $card->filter('[data-testid="estimate-card-line-up-time"]')->text());

        // Apps: the form leaves the sheet's frame and visits the page below
        $sheet = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/line-ups?kind=team&people=1', server: ['HTTP_USER_AGENT' => self::IOS_UA]);
        $form = $sheet->filter('[data-testid="line-up-people-team"]');
        self::assertSame('_top', $form->attr('data-turbo-frame'));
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

    public function testTheCollectionsDisplayMenuAndTheOtherListsCarryTheControl(): void
    {
        $browser = $this->browser(self::MEMBER);
        $this->seedLineUps();

        foreach (['/en/puzzle-collection/' . self::MEMBER, '/en/unsolved-puzzles/' . self::MEMBER, '/en/wish-list/' . self::MEMBER] as $url) {
            $page = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $page->filter('[data-testid="estimates-for-control"]'), $url);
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
        }

        // The friend - on her allow list
        $this->seedAllowList($private, self::MEMBER);

        foreach (['puzzle page', 'chooser', 'estimates for', 'wishlist (setting)'] as $name) {
            [$url, $server] = $pages[$name];
            $browser->request('GET', $url, server: $server);
            self::assertStringContainsString('Canary Lineup Private', (string) $browser->getResponse()->getContent(), "{$name}: the friend sees the name");
        }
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

    private function browser(string $player): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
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
