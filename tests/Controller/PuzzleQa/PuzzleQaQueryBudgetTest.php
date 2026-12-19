<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PuzzleQa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What puzzle Q&A costs (docs/features/home-feed/phase-5-puzzle-qa.md "Statement budget"), pinned exactly where the
 * plan names a number and as the difference to the same request with FEED_QA off where it promises "+ N". The second
 * request is counted (the first warms the caches). PUZZLE_1000_02 is solved by PLAYER_REGULAR (fixtures); PLAYER_WITH_
 * FAVORITES did not solve it.
 */
final class PuzzleQaQueryBudgetTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * viewer => [player id, the statements the section adds]
     *
     * @return iterable<string, array{null|string, int}>
     */
    public static function provideViewers(): iterable
    {
        // The guest's counts
        yield 'guest' => [null, 1];
        // sectionOf with the viewer's marks
        yield 'player who did not solve it' => [PlayerFixture::PLAYER_WITH_FAVORITES, 1];
        // + the tip gate's "solved" (only for a player whose statuses already say solved)
        yield 'player who solved it' => [PlayerFixture::PLAYER_REGULAR, 2];
    }

    #[DataProvider('provideViewers')]
    public function testThePuzzlePageCostsTheSectionOnly(null|string $playerId, int $added): void
    {
        $this->seedQa();
        $browser = self::createClient();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        $this->overrideFeatureFlagEnv('FEED_QA', false);
        $off = $this->measure($browser, '/en/puzzle/' . self::PUZZLE);
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $on = $this->measure($browser, '/en/puzzle/' . self::PUZZLE);

        self::assertSame($off + $added, $on, sprintf('off %d, on %d', $off, $on));
    }

    public function testTheQaPagesBudgets(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $question = $this->seedQa();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $this->measure($browser, '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        // account, profile, the question with its puzzle and the viewer's "solved", its answers, the layout's 2 badges
        // (Puzzled's menu row asks nothing since 2026-12-19)
        self::assertSame(6, $page, 'the question page');

        $modal = $this->measure($browser, '/en/puzzle/' . self::PUZZLE . '/questions/' . $question, ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertSame(4, $modal, 'the question in the site modal (no layout badges)');

        foreach (['questions', 'tips'] as $pane) {
            $list = $this->measure($browser, '/en/puzzle/' . self::PUZZLE . '/tips-and-questions?kind=' . $pane);
            // account, profile, the counts (with the open check and the viewer's "solved" folded in), the puzzle's header,
            // the list, the layout's 2 badges - was 10 before the two folds (Puzzled's menu row asks nothing since 2026-12-19)
            self::assertSame(7, $list, "the Q&A list ({$pane})");
        }

        $state = $this->measure($browser, '/en/hub/feed/question/state?ids=' . $question);
        self::assertSame(3, $state, 'the apps\' card refresh');

        // "Your questions and tips" - PLAYER_WITH_STRIPE has the routed question in "Asked to you" and an own tip
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at) VALUES (gen_uuid_v7(), 'tip', :puzzle, :p, 'en', 'Own budget tip', " . TestClock::SQL_NOW . ')',
            ['puzzle' => self::PUZZLE, 'p' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $page = $this->measure($browser, '/en/my-questions');
        self::assertStringContainsString('Own budget tip', (string) $browser->getResponse()->getContent(), 'no own entry - no canary');
        self::assertStringContainsString('Budget question?', (string) $browser->getResponse()->getContent(), 'nothing asked to the player - no canary');
        // the own entries, "Asked to you" (the feed mutes read inside it) + the 4 every signed-in Q&A page pays (account,
        // profile, the layout's statements - the question page is 6 with 2 of its own)
        self::assertSame(6, $page, 'Your questions and tips');
    }

    /**
     * The guest's Q&A pages (docs/features/home-feed/phase-5-puzzle-qa.md "As built: the guest view") - small and
     * pinned; the puzzle page's guest section is the "+ 1" above
     */
    public function testTheGuestQaPagesBudgets(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $question = $this->seedQa();
        // The seeded answer is a private player's - a public one makes the question a guest's
        self::bootKernel();
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), 'answer', :puzzle, :p, :q, 'en', 'Public budget answer', " . TestClock::SQL_NOW . ')',
            ['puzzle' => self::PUZZLE, 'p' => PlayerFixture::PLAYER_WITH_STRIPE, 'q' => $question],
        );
        self::ensureKernelShutdown();
        $browser = self::createClient();

        // the question with its puzzle, its answers
        self::assertSame(2, $this->measure($browser, '/en/puzzle/' . self::PUZZLE . '/questions/' . $question), 'the guest question page');

        foreach (['questions', 'tips'] as $pane) {
            // the guest section's counts (with the open check folded in), the puzzle's header, the list
            self::assertSame(3, $this->measure($browser, '/en/puzzle/' . self::PUZZLE . '/tips-and-questions?kind=' . $pane), "the guest Q&A list ({$pane})");
        }
    }

    public function testHomeCostsOneStatementMoreAndTheBellNone(): void
    {
        $this->seedQa();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->overrideFeatureFlagEnv('FEED_QA', false);
        $homeOff = $this->measure($browser, '/en/hub');
        $bellOff = $this->measure($browser, '/en/notifications');
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $homeOn = $this->measure($browser, '/en/hub');
        $bellOn = $this->measure($browser, '/en/notifications');

        self::assertSame($homeOff + 1, $homeOn, sprintf('Home: off %d, on %d (+ GetQuestionsForYou)', $homeOff, $homeOn));
        self::assertSame($bellOff, $bellOn, sprintf('the notifications page: off %d, on %d (a branch inside the existing statements)', $bellOff, $bellOn));
    }

    /**
     * A question by PLAYER_ADMIN routed to PLAYER_WITH_STRIPE (its card and bell row), an answer and a tip - the id of the
     * question
     */
    private function seedQa(): string
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $question = $database->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), 'question', :puzzle, :asker, 'en', 'Budget question?', " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ') RETURNING id::text',
            ['puzzle' => self::PUZZLE, 'asker' => PlayerFixture::PLAYER_ADMIN],
        );
        self::assertIsString($question);
        $database->executeStatement(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), 'answer', :puzzle, :p, :q, 'en', 'Budget answer', " . TestClock::SQL_NOW . ')',
            ['puzzle' => self::PUZZLE, 'p' => PlayerFixture::PLAYER_PRIVATE, 'q' => $question],
        );
        $database->executeStatement(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at) VALUES (gen_uuid_v7(), 'tip', :puzzle, :p, 'en', 'Budget tip', " . TestClock::SQL_NOW . ')',
            ['puzzle' => self::PUZZLE, 'p' => PlayerFixture::PLAYER_REGULAR],
        );
        $database->executeStatement(
            'INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . ', 1)',
            ['q' => $question, 'p' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $database->executeStatement(
            "INSERT INTO notification (id, player_id, type, notified_at, target_puzzle_qa_entry_id) VALUES (gen_uuid_v7(), :p, 'PuzzleQuestionAsked', " . TestClock::SQL_NOW . ', :q)',
            ['p' => PlayerFixture::PLAYER_WITH_STRIPE, 'q' => $question],
        );
        self::ensureKernelShutdown();

        return $question;
    }

    /**
     * @param array<string, string> $server
     */
    private function measure(KernelBrowser $browser, string $url, array $server = []): int
    {
        $browser->request('GET', $url, server: $server);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url, server: $server);
        self::assertResponseIsSuccessful($url);

        return $this->queryCount($browser);
    }
}
