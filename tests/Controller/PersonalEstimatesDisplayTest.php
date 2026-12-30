<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\RelaxSolveSeeding;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\ImageEstimates\GateV2Numbers;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ImageKind;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Personal time estimates on the pages (option C, docs/features/insights/estimates.md): a guest gets no estimate markup
 * and not one statement more; members get the puzzle page card and one line per list row (one statement per page),
 * free players the lock on the puzzle page and today's rows elsewhere, and the sheet sits on the page once.
 */
final class PersonalEstimatesDisplayTest extends WebTestCase
{
    use QueryCountAssertions;
    use RelaxSolveSeeding;

    /** What only a member with a prediction has on the page: its range and the button to what it rests on */
    private const string A_PREDICTION = '.est-card__info, [data-testid="estimate-card-zones"], [data-testid="estimate-card-more"], [data-testid="estimate-card-title"]';
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FREE = PlayerFixture::PLAYER_REGULAR;

    /** What only the estimates read */
    private const array ESTIMATE_SQL = ['listed AS (', 'image_estimate_evaluation', 'collection_item own'];

    public function testAGuestSeesNoEstimateAndNoStatementMore(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $this->startCountingQueries($browser);

        $page = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="estimate-card"], [data-testid="estimate-card-locked"], [data-testid="estimate-sheet"], [data-testid="difficulty-level"]'));
        $this->assertNoEstimateStatement($browser, 'puzzle page of a guest');
    }

    public function testAMemberGetsTheCardWithTheSameTimeTheInsightsPanelShowedBefore(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->repeatsTake(0.75);

        $page = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02);

        self::assertResponseIsSuccessful();
        $card = $page->filter('[data-testid="estimate-card"]');
        self::assertCount(1, $card);
        self::assertGreaterThan(1, $card->filter(self::A_PREDICTION)->count(), 'control: what the others must not get');
        // The range is the prediction (docs/features/insights/prediction-feel.md, decision 15): no single time, no odds, no flag yet
        self::assertStringNotContainsString('≈', $card->text());
        $bar = $card->filter('[data-testid="estimate-card-zones"]');
        self::assertSame('Likely for you', $bar->filter('.range-bar__label')->text());
        self::assertMatchesRegularExpression('/^[\d:]+–[\d:]+ (min|h)$/', $bar->filter('.range-bar__range')->text());
        self::assertGreaterThanOrEqual(3, $bar->filter('.range-bar__zone')->count());
        self::assertCount($bar->filter('.range-bar__zone--wow')->count(), $bar->filter('.range-bar__limit--fast'));
        self::assertCount(0, $bar->filter('.range-bar__flag'));
        // What it rests on is one tap away, on the time too: the button follows the bar, whose layers stay inside it
        self::assertCount(1, $card->filter('.range-bar ~ button[data-testid="estimate-card-more"]'));
        self::assertCount(1, $card->filter('button'), 'the sign that it opens is a drawing in the one button');
        self::assertCount(1, $card->filter('button[data-testid="estimate-card-more"] > i.est-card__info[aria-hidden="true"]'));
        self::assertStringContainsString('isolation: isolate;', (string) file_get_contents(__DIR__ . '/../../assets/styles/_range-bar.scss'));
        self::assertMatchesRegularExpression('/^Your (pace and|own) .*solve/', (string) $card->filter('button[data-testid="estimate-card-more"]')->attr('data-estimate-sheet-basis-value'));
        self::assertDoesNotMatchRegularExpression('/\d+ in \d+|half of/', $card->text());
        // The panel has no prediction of its own - one time per puzzle on the page
        self::assertCount(0, $page->filter('#puzzleInsights .prediction-window'));
        self::assertCount(1, $page->filter('[data-testid="estimate-sheet"]'), 'the sheet, once per page');
        self::assertCount(0, $page->filter('[data-testid="estimate-card-locked"]'));
    }

    /**
     * A prediction no better than the player's own best never reads as "you will be slower" (prediction-feel.md, decision 13)
     */
    public function testThePlayersOwnBestIsOnTheCard(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        /** @var string $solved */
        $solved = $this->connection()->fetchOne("
            SELECT pst.puzzle_id FROM puzzle_solving_time pst JOIN puzzle p ON p.id = pst.puzzle_id
            WHERE pst.player_id = :player AND pst.puzzling_type = 'solo' AND pst.suspicious = false AND pst.unboxed = false AND pst.seconds_to_solve IS NOT NULL
                AND p.hide_until IS NULL AND p.hide_image_until IS NULL
            GROUP BY pst.puzzle_id ORDER BY pst.puzzle_id LIMIT 1
        ", ['player' => self::MEMBER]);

        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = 6000 WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => self::MEMBER, 'puzzle' => $solved]);

        // The next time expected a quarter faster than the best one, then slower than it
        foreach ([[0.75, 'likely'], [1.1, 'bar_high']] as [$ratio, $outlook]) {
            $this->repeatsTake($ratio);
            $page = $browser->request('GET', '/en/puzzle/' . $solved);
            $card = $page->filter('[data-testid="estimate-card"]');
            $mine = $page->filter('[data-testid="puzzle-me"]');
            $ownBest = $mine->filter('[data-testid="estimate-card-own-best"]');
            $leads = $outlook === 'bar_high';
            self::assertCount($leads ? 1 : 0, $ownBest);
            self::assertSame($leads, str_contains((string) $mine->attr('class'), 'puzzle-me--own-leads'), 'The best time leads where the prediction is no faster than it');
            self::assertCount($leads ? 0 : 1, $mine->filter('[data-testid="my-best"]'));
            // The time stands once: in the green box with its sentence, or in the player's own row
            if ($leads) {
                self::assertSame($outlook, $ownBest->attr('data-outlook'));
                self::assertStringStartsWith('01:40:00 Your best here', $ownBest->text());
                self::assertNotSame('', $ownBest->filter('strong')->text());
            } else {
                self::assertStringContainsString('01:40:00', $mine->filter('[data-testid="my-best"]')->text());
            }
            self::assertStringNotContainsString('01:40:00', $card->text());
            self::assertCount(1, $card->filter('[data-testid="estimate-card-zones"]'));
            self::assertSame($leads ? 'Our prediction' : 'Likely for you', $card->filter('.range-bar__label')->text());
        }
    }

    public function testAnEstimatedTierIsDashedWithAQuestionMarkAndSaysEstimated(): void
    {
        // PUZZLE_500_05: 2 difficulty indices - not rated yet, estimated from its first solves
        $browser = $this->browser(player: self::MEMBER);

        $page = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_05);

        self::assertResponseIsSuccessful();
        $card = $page->filter('[data-testid="estimate-card"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('est-card--estimated', (string) $card->attr('class'));
        // Once on the page: in the line of facts, in place of "not enough data" - not on the card again
        self::assertCount(0, $card->filter('[data-testid="difficulty-level"]'));
        $level = $page->filter('.puzzle-head-difficulty [data-testid="difficulty-level"]');
        self::assertCount(1, $level);
        self::assertNotNull($level->attr('data-estimated'));
        // The coloured sign and the dark word as for a measured level, and a word that says it is a guess - once, for everybody
        self::assertStringStartsWith('color: var(--diff-', (string) $level->filter('.diff-icon')->attr('style'));
        self::assertMatchesRegularExpression('/^[\w ]+ \(estimated\)$/', trim($level->text()));
    }

    public function testAFreePlayerGetsTheLockOnThePuzzlePageAndTodaysRowsElsewhere(): void
    {
        $browser = $this->browser(player: self::FREE);

        $page = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02);
        self::assertResponseIsSuccessful();
        $lock = $page->filter('[data-testid="estimate-card-locked"]');
        self::assertCount(1, $lock);
        self::assertStringContainsString('Your time for this puzzle', $lock->text());
        self::assertSame('#membersExclusiveModal', $lock->attr('data-bs-target'));
        self::assertCount(0, $page->filter(self::A_PREDICTION . ', [data-testid="estimate-sheet"]'), 'no members-only content');

        $this->startCountingQueries($browser);
        $list = $browser->request('GET', '/en/wish-list/' . self::FREE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $list->filter('[data-testid="estimate-line"]'));
        $this->assertNoEstimateStatement($browser, 'wishlist of a free player');
    }

    public function testAMemberWhoSwitchedPredictionsOffGetsNoTimes(): void
    {
        $this->connection()->executeStatement('UPDATE player SET time_predictions_opted_out = true WHERE id = :id', ['id' => self::MEMBER]);
        $browser = $this->browser(player: self::MEMBER);

        $page = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02);

        self::assertResponseIsSuccessful();
        // They chose it: one quiet line in Insights, not on every puzzle's card
        self::assertCount(1, $page->filter('#puzzleInsights [data-testid="predictions-off"]'));
        self::assertCount(0, $page->filter('#puzzle-estimate, [data-testid="estimate-card-opted-out"]'));
        self::assertCount(0, $page->filter(self::A_PREDICTION . ', [data-testid="estimate-line"]'));
    }

    public function testListsShowOneLinePerRowForOneStatementMore(): void
    {
        $browser = $this->browser(player: self::MEMBER);

        foreach (['system collection', 'wishlist', 'unsolved', 'marketplace'] as $name) {
            // Once unprofiled: a session's first request does one-off work
            $browser->request('GET', $this->pages()[$name]);
            $this->startCountingQueries($browser);
            $page = $browser->request('GET', $this->pages()[$name]);
            self::assertResponseIsSuccessful();

            $lines = $page->filter('[data-testid="estimate-line"]');
            self::assertGreaterThan(0, $lines->count(), "{$name}: estimate lines");
            $this->assertLinesAreWellFormed($lines, $name);
            // The difficulty is said once, on the picture: the line keeps its level for the sheet only
            self::assertGreaterThan(0, $lines->filter('span[hidden] > [data-testid="difficulty-level"]')->count(), "{$name}: levels for the sheet");
            self::assertCount(0, $lines->filter('.est-line > [data-testid="difficulty-level"]'), "{$name}: no level to see");
            $lines->each(static function (Crawler $line) use ($name): void {
                $level = $line->filter('[data-testid="difficulty-level"]');

                if ($level->count() > 0) {
                    $corner = $line->closest('[data-puzzle-id], .offer-card')?->filter('[data-testid="difficulty-corner"]');
                    self::assertSame(trim($level->text()), $corner?->attr('title'), "{$name}: the picture says the same");
                }
            });
            self::assertCount(1, $page->filter('[data-testid="estimate-sheet"]'), "{$name}: one sheet");
            self::assertSame(1, self::statementsWith($this->executedSql($browser), 'listed AS ('), "{$name}: one statement for the whole list");
        }
    }

    public function testAPuzzleNobodyHasSolvedShowsThePictureEstimateOnlyWhereItsGatePassed(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->storePictureEstimate($browser, PuzzleFixture::PUZZLE_500_04, 0.3, 'box_front');
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_04;

        // No gate record yet: closed - no time, and the prior alone is never shown either
        $page = $browser->request('GET', $url);
        self::assertCount(1, $page->filter('[data-testid="estimate-card-none"]'));
        self::assertCount(0, $page->filter(self::A_PREDICTION . ', .puzzle-me--own-first, [data-testid="predictions-off"]'));

        // 500 pieces × box passed its gate
        $this->storeGateRecord($browser, passing: true);
        $this->startCountingQueries($browser);
        $page = $browser->request('GET', $url);
        $card = $page->filter('[data-testid="estimate-card"]');
        self::assertGreaterThan(0, $card->filter(self::A_PREDICTION)->count());
        self::assertStringContainsString('est-card--estimated', (string) $card->attr('class'));
        self::assertStringStartsWith('Your pace and the picture of the box', (string) $card->filter('[data-testid="estimate-card-more"]')->attr('data-estimate-sheet-basis-value'));
        self::assertCount(1, $page->filter('.puzzle-head-difficulty [data-testid="difficulty-level"][data-estimated]'));
        $gateReads = array_filter($this->executedSql($browser), static fn (string $sql): bool => str_contains($sql, 'image_estimate_evaluation'));
        self::assertCount(1, $gateReads, 'the gate record, once per request');

        // A failing record closes it again
        $this->storeGateRecord($browser, passing: false);
        $page = $browser->request('GET', $url);
        self::assertCount(1, $page->filter('[data-testid="estimate-card-none"]'));
    }

    public function testAPassingRecordOfAnotherEstimateGenerationKeepsThePictureClosed(): void
    {
        // The record measured generation A ("… 0.9.0"); the puzzle's estimate is generation B ("… 1.0.0") - a derive
        // model change nobody has evaluated yet: closed, whatever A's numbers say
        $browser = $this->browser(player: self::MEMBER);
        $this->storePictureEstimate($browser, PuzzleFixture::PUZZLE_500_04, 0.3, 'box_front');
        $this->storeGateRecord($browser, passing: true, generation: 'ridge-siglip2-dinov2 0.9.0');

        $page = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_04);

        self::assertCount(1, $page->filter('[data-testid="estimate-card-none"]'));
        self::assertCount(0, $page->filter(self::A_PREDICTION));

        // "Not enough data" never stands before a result of the player's own
        $this->seedRelaxSolve(self::MEMBER, PuzzleFixture::PUZZLE_500_04, daysAgo: 2);
        $page = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_04);
        self::assertCount(1, $page->filter('.puzzle-me--own-first [data-testid="my-relax-summary"]'));
        self::assertCount(1, $page->filter('.puzzle-me--own-first [data-testid="estimate-card-none"]'));
    }

    public function testASecretPuzzleOnAListHasNoEstimate(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $url = $this->pages()['system collection'];

        $page = $browser->request('GET', $url);
        $withLine = $page->filter('[data-testid="estimate-line"]')->each(static fn (Crawler $line): string => (string) $line->closest('[data-puzzle-id]')?->attr('data-puzzle-id'));
        self::assertNotSame([], $withLine);
        $secret = $withLine[0];

        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle SET hide_until = " . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['id' => $secret]);

        $page = $browser->request('GET', $url);
        self::assertCount(0, $page->filter('[data-puzzle-id="' . $secret . '"] [data-testid="estimate-line"]'), 'no estimate while the puzzle is secret');
    }

    /**
     * The statements the estimates cost (estimates.md "Cost"): the puzzle page = 1 estimate statement (no
     * GetPlayerPrediction of its own any more) + the collection rank when the puzzle is in a collection (+ the gate record
     * only for a k = 0 picture candidate - none here); the Picker = 1 for the cards (no GetPlayerPredictions); a custom
     * collection = 1.
     */
    public function testTheStatementBudgets(): void
    {
        $sql = [];
        $urls = [
            'puzzle page' => '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02,
            'picker' => '/en/what-to-solve-next?seed=6c6c6c6c&pieces=500',
            'custom collection' => '/en/collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL,
        ];

        $browser = $this->browser(player: self::MEMBER);

        foreach ($urls as $name => $url) {
            $browser->request('GET', $url);
            $this->startCountingQueries($browser);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($name);
            $sql[$name] = $this->executedSql($browser);
        }

        $count = self::statementsWith(...);
        $predictionStatements = self::predictionStatements(...);

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $inCollection = $connection->fetchOne('SELECT EXISTS (SELECT 1 FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle)', ['player' => self::MEMBER, 'puzzle' => PuzzleFixture::PUZZLE_500_02]) === true ? 1 : 0;

        // Puzzle page
        $on = $sql['puzzle page'];
        self::assertSame(1, $count($on, 'listed AS ('), 'one estimate statement');
        self::assertSame($inCollection, $count($on, 'collection_item own'), 'the collection rank only for a puzzle in a collection');
        self::assertSame(0, $count($on, 'image_estimate_evaluation'), 'no gate record without a k = 0 picture candidate');
        self::assertSame(0, $predictionStatements($on), 'no GetPlayerPrediction statement');

        // On a list of puzzles the member does not have, nothing is "the hardest in your collection"
        self::assertSame(1, $inCollection, 'No canary: the puzzle is in no collection');
        $connection->executeStatement("UPDATE collection SET type = 'to_do' WHERE player_id = :player", ['player' => self::MEMBER]);
        $connection->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND collection_id IS NULL', ['player' => self::MEMBER]);
        $this->startCountingQueries($browser);
        $browser->request('GET', $urls['puzzle page']);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $count($this->executedSql($browser), 'collection_item own'));

        // Picker
        $on = $sql['picker'];
        self::assertSame(1, $count($on, 'listed AS ('));
        self::assertSame(0, $predictionStatements($on), 'no GetPlayerPredictions statement for the cards');

        // Custom collection
        self::assertSame(1, $count($sql['custom collection'], 'listed AS ('));
    }

    public function testTheRetiredPredictionsModeShowsTheEstimateLineWithoutLoadingThePredictionsTwice(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET collection_display_mode = 'times_predictions' WHERE id = :id", ['id' => self::MEMBER]);
        $url = $this->pages()['system collection'];

        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $page = $browser->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $page->filter('[data-testid="estimate-line"]')->count());
        self::assertGreaterThan(0, $page->filter('.collection-my-times')->count(), 'the display mode still shows the own times');
        self::assertCount(0, $page->filter('.collection-prediction'), 'no prediction pill any more');

        foreach ($this->executedSql($browser) as $statement) {
            self::assertStringNotContainsString('json_object_agg(from_attempt, median_ratio)', $statement, 'GetPlayerPredictions is not loaded a second time');
        }
    }

    public function testThePickerCardCarriesTheLine(): void
    {
        $browser = $this->browser(player: self::MEMBER);

        $page = $browser->request('GET', '/en/what-to-solve-next?seed=6c6c6c6c&pieces=500');

        self::assertResponseIsSuccessful();
        $cards = $page->filter('.puzzle-picker-card');
        self::assertGreaterThan(0, $cards->count());
        self::assertCount($cards->filter('.puzzle-picker-estimate')->count() + $cards->filter('.puzzle-picker-prediction-unavailable')->count(), $cards);
        self::assertCount(0, $cards->filter('.puzzle-picker-prediction'), 'the old prediction row gives way');
    }

    /**
     * @return array<string, string>
     */
    private function pages(): array
    {
        return [
            'puzzle page' => '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02,
            'unrated puzzle page' => '/en/puzzle/' . PuzzleFixture::PUZZLE_500_05,
            'system collection' => '/en/puzzle-collection/' . self::MEMBER,
            'wishlist' => '/en/wish-list/' . self::MEMBER,
            'unsolved' => '/en/unsolved-puzzles/' . self::MEMBER,
            'picker' => '/en/what-to-solve-next?seed=6c6c6c6c&pieces=500',
            'marketplace' => '/en/marketplace',
        ];
    }

    private function assertLinesAreWellFormed(Crawler $lines, string $name): void
    {
        $lines->each(static function (Crawler $line) use ($name): void {
            self::assertSame('button', $line->nodeName(), "{$name}: a button");
            self::assertSame('button', $line->attr('type'));
            self::assertSame('estimate-sheet', $line->attr('data-controller'));
            // The range; the player's own best or the typical time of the size where there is none to show
            self::assertMatchesRegularExpression('/^([\d:]+–[\d:]+ (min|h)|[\d:]+|≈.+)$/u', trim($line->filter('.est-line__time')->text()), $name);
            self::assertSame($line->attr('data-basis') === 'community', str_starts_with(trim($line->filter('.est-line__time')->text()), '≈'), $name);
            self::assertNotSame('', (string) $line->attr('data-estimate-sheet-time-value'));
            self::assertNotSame('', (string) $line->attr('data-estimate-sheet-basis-value'));

            if ($line->filter('[data-testid="difficulty-level"][data-estimated]')->count() > 0) {
                self::assertStringContainsString('(estimated)', $line->text(), "{$name}: an estimated tier says so");
            }
        });
    }

    /**
     * @param list<string> $statements
     */
    private static function statementsWith(array $statements, string $marker): int
    {
        return count(array_filter($statements, static fn (string $statement): bool => str_contains($statement, $marker)));
    }

    /**
     * GetPlayerPrediction (one puzzle) and GetPlayerPredictions (many): what the estimate statement replaces. The logged
     * SQL carries positional placeholders, so no marker names a parameter.
     *
     * @param list<string> $statements
     */
    private static function predictionStatements(array $statements): int
    {
        $markers = ['AS solved_at', 'SELECT pieces_count FROM puzzle WHERE id =', 'AND from_attempt =', 'global_improvement_ratio WHERE pieces_count', 'AS model_parameters', 'json_object_agg(from_attempt, median_ratio)', 'ORDER BY pst.puzzle_id, COALESCE', 'own_pace AS ('];

        return count(array_filter($statements, static function (string $statement) use ($markers): bool {
            // The estimate's own statement, and the count of the "N player photos" link (its `solved_at` is a photo's
            // date - docs/features/result-photos.md "As built: phase 3")
            if (str_contains($statement, 'listed AS (') || str_contains($statement, 'shown AS MATERIALIZED')) {
                return false;
            }

            foreach ($markers as $marker) {
                if (str_contains($statement, $marker)) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function storePictureEstimate(KernelBrowser $browser, string $puzzleId, float $logDifficulty, string $artworkKind): void
    {
        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        $image = 'box-' . $puzzleId . '.jpg';
        $fingerprint = PuzzleImageFingerprint::of($image);
        $connection->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => $image, 'id' => $puzzleId]);
        $connection->executeStatement(
            "INSERT INTO puzzle_difficulty_estimate (puzzle_id, model, model_version, log_difficulty, log_p10, log_p90, out_of_fold, training_size, image_fingerprint, computed_at, received_at)
            VALUES (:puzzle, 'ridge-siglip2-dinov2', '1.0.0', :log, :p10, :p90, true, 4979, :fingerprint, " . TestClock::SQL_NOW . ", " . TestClock::SQL_NOW . ")",
            ['puzzle' => $puzzleId, 'log' => $logDifficulty, 'p10' => $logDifficulty - 0.2, 'p90' => $logDifficulty + 0.25, 'fingerprint' => $fingerprint],
        );
        $connection->executeStatement(
            "INSERT INTO puzzle_image_analysis (id, puzzle_id, analyzer, analyzer_version, image_fingerprint, result, analyzed_at, received_at)
            VALUES (:id, :puzzle, 'artwork', '1.0.0', :fingerprint, CAST(:result AS jsonb), NULL, " . TestClock::SQL_NOW . ")",
            ['id' => Uuid::uuid7()->toString(), 'puzzle' => $puzzleId, 'fingerprint' => $fingerprint, 'result' => json_encode(['kind' => $artworkKind], JSON_THROW_ON_ERROR)],
        );
    }

    private function storeGateRecord(KernelBrowser $browser, bool $passing, string $generation = 'ridge-siglip2-dinov2 1.0.0'): void
    {
        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        $group = ['spearman' => $passing ? 0.72 : 0.41] + GateV2Numbers::passing(PiecesGroup::FiveHundred->value, ImageKind::Box->value, $generation);
        $connection->executeStatement(
            "INSERT INTO image_estimate_evaluation (id, evaluated_at, model_version, newer_than, measured_min_indices, groups, overall, by_k, gate_version)
            VALUES (:id, " . TestClock::SQL_NOW . " + (:offset * INTERVAL '1 second'), :version, " . TestClock::SQL_NOW . " - INTERVAL '1 year', 10, CAST(:groups AS jsonb), '{}', '[]', 2)",
            ['id' => Uuid::uuid7()->toString(), 'offset' => $passing ? 1 : 2, 'version' => TimePredictionCalculator::MODEL_VERSION, 'groups' => json_encode([$group], JSON_THROW_ON_ERROR)],
        );
    }

    private function assertNoEstimateStatement(KernelBrowser $browser, string $name): void
    {
        foreach ($this->executedSql($browser) as $sql) {
            foreach (self::ESTIMATE_SQL as $marker) {
                self::assertStringNotContainsString($marker, $sql, "{$name}: no estimate statement");
            }
        }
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
     * Every repeat takes this share of the time before it (the fixtures' few repeats would make the next one slower)
     */
    private function repeatsTake(float $ratio): void
    {
        $this->connection()->executeStatement('UPDATE player_improvement_ratio SET median_ratio = :ratio', ['ratio' => $ratio]);
        $this->connection()->executeStatement('UPDATE global_improvement_ratio SET median_ratio = :ratio', ['ratio' => $ratio]);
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
