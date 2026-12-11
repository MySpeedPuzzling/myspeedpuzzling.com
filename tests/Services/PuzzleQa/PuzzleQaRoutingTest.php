<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleQa;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\RoutePuzzleQuestion;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaRouting;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Who is asked (docs/features/home-feed/phase-5-puzzle-qa.md "Routing: who is asked") - the heart of the phase, every
 * rule and cap pinned. PUZZLE_1000_02 is solved by PLAYER_REGULAR, PLAYER_PRIVATE and PLAYER_WITH_STRIPE; PLAYER_ADMIN
 * asks (no block with any of them).
 */
final class PuzzleQaRoutingTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;
    private const string ASKER = PlayerFixture::PLAYER_ADMIN;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testEverySolverIsACandidateButNeverTheAsker(): void
    {
        $question = $this->question(self::ASKER);

        self::assertEqualsCanonicalizing(
            [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_WITH_STRIPE],
            $this->routing()->candidatesFor($question),
        );

        $own = $this->question(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNotContains(PlayerFixture::PLAYER_WITH_STRIPE, $this->routing()->candidatesFor($own));
    }

    public function testATimeNeedingVerificationIsNoSolve(): void
    {
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_40]);

        self::assertNotContains(PlayerFixture::PLAYER_WITH_STRIPE, $this->routing()->candidatesFor($this->question(self::ASKER)));
    }

    public function testAnUnfinishedResultIsNoSolve(): void
    {
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET pieces_placed = 500, seconds_to_solve = NULL WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_40]);

        self::assertNotContains(PlayerFixture::PLAYER_WITH_STRIPE, $this->routing()->candidatesFor($this->question(self::ASKER)));
    }

    public function testInactivePlayersAndImportsAreNotAsked(): void
    {
        // Every result of PLAYER_WITH_STRIPE older than 60 days: not active
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . " - INTERVAL '90 days' WHERE player_id = :p", ['p' => PlayerFixture::PLAYER_WITH_STRIPE]);
        self::assertNotContains(PlayerFixture::PLAYER_WITH_STRIPE, $this->routing()->candidatesFor($this->question(self::ASKER)));

        // A recent spreadsheet import makes nobody active
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . ", created_via = 'spreadsheet_import' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_40]);
        self::assertNotContains(PlayerFixture::PLAYER_WITH_STRIPE, $this->routing()->candidatesFor($this->question(self::ASKER)));
    }

    public function testTheSwitchAndTheFeedMutesAreKept(): void
    {
        $this->db()->executeStatement(
            "INSERT INTO feed_settings (player_id, updated_at, finishes_from, kinds, hidden_player_ids, dismissed_beaten, settings_version) VALUES (:p, " . TestClock::SQL_NOW . ", 'everyone', '{\"questions\": false}', '[]', '{}', 1)",
            ['p' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $this->db()->executeStatement(
            "INSERT INTO feed_settings (player_id, updated_at, finishes_from, kinds, hidden_player_ids, dismissed_beaten, settings_version) VALUES (:p, " . TestClock::SQL_NOW . ", 'everyone', '{}', :muted, '{}', 1)",
            ['p' => PlayerFixture::PLAYER_REGULAR, 'muted' => json_encode([self::ASKER])],
        );

        self::assertSame([PlayerFixture::PLAYER_PRIVATE], $this->routing()->candidatesFor($this->question(self::ASKER)));
    }

    public function testWhileDarkOnlyAdminsAreAsked(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', false);
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->db()->executeStatement('UPDATE player SET is_admin = true WHERE id = :p', ['p' => PlayerFixture::PLAYER_REGULAR]);

        self::assertSame([PlayerFixture::PLAYER_REGULAR], $this->routing()->candidatesFor($this->question(PlayerFixture::PLAYER_WITH_STRIPE)));
    }

    public function testTheCaps(): void
    {
        // Two asks in the last 7 days: no more this week
        $this->ask(PlayerFixture::PLAYER_REGULAR, '3 days');
        $this->ask(PlayerFixture::PLAYER_REGULAR, '5 days');
        // One ask in the last 24 hours: no more today
        $this->ask(PlayerFixture::PLAYER_PRIVATE, '2 hours');

        self::assertSame([PlayerFixture::PLAYER_WITH_STRIPE], $this->routing()->candidatesFor($this->question(self::ASKER)));
    }

    public function testNeverTwiceForTheSamePuzzleWithin30Days(): void
    {
        $earlier = $this->question(PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->db()->executeStatement('INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . " - INTERVAL '20 days', 1)", ['q' => $earlier, 'p' => PlayerFixture::PLAYER_WITH_STRIPE]);

        self::assertNotContains(PlayerFixture::PLAYER_WITH_STRIPE, $this->routing()->candidatesFor($this->question(self::ASKER)));
    }

    public function testFatigueAfterThreeUnansweredAsks(): void
    {
        foreach (['10 days', '12 days', '14 days'] as $ago) {
            $this->ask(PlayerFixture::PLAYER_WITH_STRIPE, $ago);
        }

        self::assertNotContains(PlayerFixture::PLAYER_WITH_STRIPE, $this->routing()->candidatesFor($this->question(self::ASKER)));
    }

    /**
     * An ask stops needing the receiver when somebody else settled it (the asker's "This helped" on another answer, or
     * RETIRED_AT answers - the card is gone) or the asker deleted it: such asks never count as ignored
     */
    public function testQuestionsSettledBySomebodyElseNeverTireTheReceiver(): void
    {
        $helped = $this->ask(PlayerFixture::PLAYER_WITH_STRIPE, '10 days');
        $answer = $this->answer($helped, PlayerFixture::PLAYER_REGULAR);
        $this->db()->executeStatement('INSERT INTO puzzle_qa_helpful (entry_id, player_id, created_at) VALUES (:e, :p, ' . TestClock::SQL_NOW . ')', ['e' => $answer, 'p' => PlayerFixture::PLAYER_WITH_FAVORITES]);

        $retired = $this->ask(PlayerFixture::PLAYER_WITH_STRIPE, '12 days');
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN] as $answerer) {
            $this->answer($retired, $answerer);
        }

        $deleted = $this->ask(PlayerFixture::PLAYER_WITH_STRIPE, '14 days');
        $this->db()->executeStatement('UPDATE puzzle_qa_entry SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $deleted]);

        self::assertContains(PlayerFixture::PLAYER_WITH_STRIPE, $this->routing()->candidatesFor($this->question(self::ASKER)));

        // One more ask that still needed them and went unanswered is not enough either - fatigue needs three of them
        $this->db()->executeStatement('UPDATE puzzle_qa_entry SET deleted_at = NULL WHERE id = :id', ['id' => $deleted]);
        self::assertContains(PlayerFixture::PLAYER_WITH_STRIPE, $this->routing()->candidatesFor($this->question(self::ASKER)));
    }

    public function testTheQuestionsLanguageGoesFirst(): void
    {
        $this->db()->executeStatement("UPDATE player SET locale = 'de' WHERE id = :p", ['p' => PlayerFixture::PLAYER_PRIVATE]);
        $question = $this->question(self::ASKER, 'de');

        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $this->routing()->candidatesFor($question)[0] ?? null);
        self::assertCount(1, $this->routing()->candidatesFor($question, 1));
    }

    public function testWaveOneStampsTheQuestionAndAsksAtMostFive(): void
    {
        $question = $this->question(self::ASKER, 'en', routed: false);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RoutePuzzleQuestion($question, 1));

        self::assertNotNull($this->db()->fetchOne('SELECT routed_at FROM puzzle_qa_entry WHERE id = :id', ['id' => $question]));
        self::assertSame(3, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_question_ask WHERE question_id = :id', ['id' => $question])));
        self::assertSame(3, self::asInt($this->db()->fetchOne("SELECT COUNT(*) FROM notification WHERE type = 'PuzzleQuestionAsked'")));

        // Wave 2 finds nobody new: never twice per question
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RoutePuzzleQuestion($question, 2));
        self::assertSame(3, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_question_ask WHERE question_id = :id', ['id' => $question])));
    }

    public function testWaveTwoSkipsAnAnsweredQuestion(): void
    {
        $question = $this->question(self::ASKER);
        $this->db()->executeStatement(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), 'answer', :puzzle, :p, :q, 'en', 'Answered', " . TestClock::SQL_NOW . ')',
            ['puzzle' => self::PUZZLE, 'p' => PlayerFixture::PLAYER_WITH_FAVORITES, 'q' => $question],
        );

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RoutePuzzleQuestion($question, 2));

        self::assertSame(0, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_question_ask WHERE question_id = :id', ['id' => $question])));
    }

    public function testARecordedAskRechecksTheCaps(): void
    {
        $this->ask(PlayerFixture::PLAYER_WITH_STRIPE, '1 hour');

        self::assertFalse($this->routing()->recordAsk($this->question(self::ASKER), PlayerFixture::PLAYER_WITH_STRIPE, 1), 'a cap reached by another question meanwhile');
    }

    private function ask(string $playerId, string $ago): string
    {
        $other = $this->question(PlayerFixture::PLAYER_WITH_FAVORITES, 'en', puzzle: PuzzleFixture::PUZZLE_500_05);
        $this->db()->executeStatement(
            'INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . " - CAST(:ago AS INTERVAL), 1)",
            ['q' => $other, 'p' => $playerId, 'ago' => $ago],
        );

        return $other;
    }

    private function answer(string $questionId, string $playerId): string
    {
        return self::asText($this->db()->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), 'answer', :puzzle, :p, :q, 'en', 'Sort the edges', " . TestClock::SQL_NOW . ') RETURNING id::text',
            ['puzzle' => PuzzleFixture::PUZZLE_500_05, 'p' => $playerId, 'q' => $questionId],
        ));
    }

    private function question(string $askerId, string $language = 'en', bool $routed = true, string $puzzle = self::PUZZLE): string
    {
        return self::asText($this->db()->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), 'question', :puzzle, :p, :language, 'Hard?', " . TestClock::SQL_NOW . ', ' . ($routed ? TestClock::SQL_NOW : 'NULL') . ') RETURNING id::text',
            ['puzzle' => $puzzle, 'p' => $askerId, 'language' => $language],
        ));
    }

    private function routing(): PuzzleQaRouting
    {
        return self::getContainer()->get(PuzzleQaRouting::class);
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private static function asInt(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private static function asText(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
