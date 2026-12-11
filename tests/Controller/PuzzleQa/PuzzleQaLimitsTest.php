<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PuzzleQa;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The Q&A rate limits (docs/features/home-feed/phase-5-puzzle-qa.md D-limits): 3 questions a day per player, 10 answers
 * in 10 minutes. The test environment sets the limiters out of reach (their cache outlives the test and the run), so
 * the limiters are swapped here for in-memory ones of production's shape (config/packages/rate_limiter.php).
 */
final class PuzzleQaLimitsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $this->browser = self::createClient();
        $this->browser->disableReboot();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheFourthQuestionOfADayIsRefused(): void
    {
        $this->limiter('puzzle_question_per_player', 3, '24 hours');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03] as $puzzle) {
            $this->post('/en/puzzle/' . $puzzle . '/questions/ask', ['text' => 'Within the limit?', 'language' => 'en']);
            self::assertResponseStatusCodeSame(303, $puzzle);
        }

        $this->post('/en/puzzle/' . PuzzleFixture::PUZZLE_500_04 . '/questions/ask', ['text' => 'One too many?', 'language' => 'en']);
        self::assertResponseStatusCodeSame(429);
        self::assertSame(3, $this->rowCount("SELECT COUNT(*) FROM puzzle_qa_entry WHERE kind = 'question'"));
    }

    public function testTheEleventhAnswerIn10MinutesIsRefused(): void
    {
        $this->limiter('puzzle_answer_per_player', 10, '10 minutes');
        $questions = [];

        for ($i = 0; $i < 11; $i++) {
            $id = $this->db()->fetchOne(
                "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), 'question', :puzzle, :player, 'en', :text, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ') RETURNING id::text',
                ['puzzle' => PuzzleFixture::PUZZLE_1000_02, 'player' => PlayerFixture::PLAYER_ADMIN, 'text' => 'Question ' . $i],
            );
            self::assertIsString($id);
            $questions[] = $id;
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (array_slice($questions, 0, 10) as $question) {
            $this->post('/en/puzzle-qa/' . $question . '/answer', ['text' => 'Within the limit']);
            self::assertResponseStatusCodeSame(303);
        }

        $this->post('/en/puzzle-qa/' . $questions[10] . '/answer', ['text' => 'One too many']);
        self::assertResponseStatusCodeSame(429);
        self::assertSame(10, $this->rowCount("SELECT COUNT(*) FROM puzzle_qa_entry WHERE kind = 'answer'"));
    }

    private function limiter(string $name, int $limit, string $interval): void
    {
        self::getContainer()->set('limiter.' . $name, new RateLimiterFactory(
            ['id' => $name, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => $interval],
            new InMemoryStorage(),
        ));
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $path, array $fields): void
    {
        $this->browser->request('POST', $path, ['_token' => 'csrf-token', ...$fields], server: ['HTTP_ORIGIN' => 'http://localhost']);
    }

    private function rowCount(string $sql): int
    {
        $count = $this->db()->fetchOne($sql);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
