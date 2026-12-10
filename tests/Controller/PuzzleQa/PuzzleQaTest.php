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

/**
 * Puzzle Q&A end to end (docs/features/home-feed/phase-5-puzzle-qa.md): a question routed to the players who solved the
 * puzzle at ask time (wave 1 runs in the request), answered, marked helpful, its bell rows; tips only after a solve, one
 * per player; the puzzle page's section for a player, the guest's count line, nothing while dark; edit windows, delete,
 * admin remove; blocks and private players on the page.
 *
 * PUZZLE_1000_02 is solved by PLAYER_REGULAR, PLAYER_PRIVATE and PLAYER_WITH_STRIPE (fixtures, all within 60 days).
 */
final class PuzzleQaTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAQuestionReachesTheSolversAndTheirAnswersReachTheAsker(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Are the sky pieces all the same shape?', 'language' => 'en']);
        self::assertResponseStatusCodeSame(303);

        $question = $this->db()->fetchAssociative("SELECT id::text AS id, routed_at, language FROM puzzle_qa_entry WHERE kind = 'question' AND player_id = :p", ['p' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsArray($question);
        $questionId = self::asText($question['id']);
        self::assertNotNull($question['routed_at'], 'wave 1 ran in the request');
        self::assertSame('en', $question['language']);

        // The solvers, never the asker - and never across a block (PLAYER_REGULAR blocks PLAYER_PRIVATE, fixtures)
        $asked = $this->db()->fetchFirstColumn('SELECT player_id::text FROM puzzle_question_ask WHERE question_id = :q ORDER BY player_id', ['q' => $questionId]);
        self::assertSame([PlayerFixture::PLAYER_WITH_STRIPE], $asked);
        self::assertSame(1, $this->notifications('PuzzleQuestionAsked'));

        // The asker's page says it was sent - never to whom, never how many
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#puzzle-qa', 'Are the sky pieces all the same shape?');
        self::assertSelectorTextContains('#puzzle-qa', 'Sent to puzzlers who solved it');

        // A second unanswered question on the same puzzle is refused
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'And another one?', 'language' => 'en']);
        self::assertResponseStatusCodeSame(422);

        // A solver answers - the asker gets one row, reopened by the next answer
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->post('/en/puzzle-qa/' . $questionId . '/answer', ['text' => 'Yes - sort them by the knobs.']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->notifications('PuzzleQuestionAnswered'));

        $answer = $this->db()->fetchAssociative("SELECT id::text AS id, language, puzzle_id::text AS puzzle_id FROM puzzle_qa_entry WHERE kind = 'answer'");
        self::assertIsArray($answer);
        $answerId = self::asText($answer['id']);
        self::assertSame('en', $answer['language'], 'an answer takes the question\'s language');
        self::assertSame(self::PUZZLE, $answer['puzzle_id']);

        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $questionId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.qa-question-body', 'Yes - sort them by the knobs.');
        self::assertSelectorTextContains('.qa-question-body', 'Solved it');

        // The asker cannot answer their own question; their question is frozen now
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle-qa/' . $questionId . '/answer', ['text' => 'Me too']);
        self::assertResponseStatusCodeSame(404);
        $this->post('/en/puzzle-qa/' . $questionId . '/edit', ['text' => 'Changed after an answer', 'language' => 'en']);
        self::assertResponseStatusCodeSame(422);

        // The bell names the answerer
        $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('answered your question about', (string) $this->browser->getResponse()->getContent());

        // The asker's "This helped" thanks the answer's author once, in-app only
        $this->post('/en/puzzle-qa/' . $answerId . '/helpful', ['on' => '1']);
        self::assertSame(1, $this->notifications('PuzzleAnswerHelpful'));
        self::assertSame(1, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_qa_helpful WHERE entry_id = :e', ['e' => $answerId])));

        // ... and the asker may ask again
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Which corner first?', 'language' => 'en']);
        self::assertResponseStatusCodeSame(303);
    }

    public function testHelpfulIsNeverOnOnesOwnEntryNorOnAQuestion(): void
    {
        $tip = $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Start with the border.');
        $question = $this->seed('question', PlayerFixture::PLAYER_PRIVATE, 'Hard?');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle-qa/' . $tip . '/helpful', ['on' => '1']);
        $this->post('/en/puzzle-qa/' . $question . '/helpful', ['on' => '1']);

        self::assertSame(0, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_qa_helpful')));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->post('/en/puzzle-qa/' . $tip . '/helpful', ['on' => '1']);
        self::assertSame(1, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_qa_helpful')));
        $this->post('/en/puzzle-qa/' . $tip . '/helpful', ['on' => '0']);
        self::assertSame(0, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_qa_helpful')), 'a toggle');
    }

    public function testATipNeedsASolveAndAPlayerHasOne(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->post('/en/puzzle/' . self::PUZZLE . '/tip', ['text' => 'Easy one', 'language' => 'en']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Only players who solved this puzzle can leave a tip.', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle/' . self::PUZZLE . '/tip', ['text' => 'Do the frame first.', 'language' => 'de']);
        self::assertResponseStatusCodeSame(303);
        $this->post('/en/puzzle/' . self::PUZZLE . '/tip', ['text' => 'Do the windows first.', 'language' => 'en']);
        self::assertResponseStatusCodeSame(303);

        $tips = $this->db()->fetchAllAssociative("SELECT content, language, edited_at FROM puzzle_qa_entry WHERE kind = 'tip' AND player_id = :p", ['p' => PlayerFixture::PLAYER_REGULAR]);
        self::assertCount(1, $tips, 'a second tip changes the first');
        self::assertSame('Do the windows first.', $tips[0]['content']);
        self::assertSame('en', $tips[0]['language']);
        self::assertNotNull($tips[0]['edited_at']);
    }

    public function testATextTooLongIsRefusedWithTheTextKept(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $long = str_repeat('a', 281);
        $this->post('/en/puzzle/' . self::PUZZLE . '/tip', ['text' => $long, 'language' => 'en']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('at most 280 characters', (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, self::asInt($this->db()->fetchOne("SELECT COUNT(*) FROM puzzle_qa_entry WHERE kind = 'tip'")));
    }

    public function testAGuestSeesTheCountsOnly(): void
    {
        $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Secret strategy for members.');
        $this->seed('question', PlayerFixture::PLAYER_PRIVATE, 'A question only signed-in players read?');

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();

        $section = $crawler->filter('#puzzle-qa');
        self::assertCount(1, $section);
        self::assertStringContainsString('1 tip and 1 question from puzzlers.', $section->text());
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('Secret strategy for members.', $html);
        self::assertStringNotContainsString('A question only signed-in players read?', $html);
        self::assertCount(0, $section->filter('img'), 'no avatar - the puzzle\'s own picture stays the preview candidate');
    }

    public function testAGuestSeesNothingWhenThereIsNothing(): void
    {
        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#puzzle-qa'));
    }

    public function testThePuzzlePageIsTodaysWhileDark(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', false);
        $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Hidden while dark');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#puzzle-qa'));
        self::assertCount(0, $crawler->filter('.qa-entry-line'));
        self::assertCount(0, $crawler->filter('.puzzle-layout.has-qa'));
    }

    public function testASignedInPlayerReadsTipsAndQuestionsWithAMaskedPrivateAuthor(): void
    {
        $this->seed('tip', PlayerFixture::PLAYER_PRIVATE, 'Private player tip text.');
        $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'Public player tip text.');
        // Not on PLAYER_PRIVATE's allow list, no block either way
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();

        $section = $crawler->filter('#puzzle-qa');
        self::assertStringContainsString('Private player tip text.', $section->text());
        self::assertStringContainsString('Public player tip text.', $section->text());
        self::assertStringContainsString('Hidden Puzzler', $section->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $section->html(), 'a masked author carries no id');
    }

    public function testABlockedAuthorsTipIsHiddenAndTheBlockedSidesAnswerIsShadowed(): void
    {
        $this->db()->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')", [
            'blocker' => PlayerFixture::PLAYER_REGULAR,
            'blocked' => PlayerFixture::PLAYER_WITH_STRIPE,
        ]);
        $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'Tip of a blocked player.');
        $question = $this->seed('question', PlayerFixture::PLAYER_REGULAR, 'Question of the blocker?');

        // The blocked side answers the blocker's question: accepted the same way, notifies nobody
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->post('/en/puzzle-qa/' . $question . '/answer', ['text' => 'Shadowed answer text.']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->notifications('PuzzleQuestionAnswered'));

        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertStringContainsString('Shadowed answer text.', (string) $this->browser->getResponse()->getContent(), 'its author sees it');

        // The blocker sees neither the tip nor the answer
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertStringNotContainsString('Tip of a blocked player.', (string) $this->browser->getResponse()->getContent());
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertStringNotContainsString('Shadowed answer text.', (string) $this->browser->getResponse()->getContent());

        // A third viewer does not see the shadowed answer either
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Shadowed answer text.', (string) $this->browser->getResponse()->getContent());
    }

    public function testOnlyTheAuthorDeletesAndAnAdminRemoves(): void
    {
        $tip = $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'Somebody else\'s tip.');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle-qa/' . $tip . '/delete', []);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/admin/puzzle-qa/' . $tip . '/remove', []);
        self::assertSame('moderator', $this->db()->fetchOne('SELECT deleted_by FROM puzzle_qa_entry WHERE id = :id', ['id' => $tip]));
        self::assertSame(1, self::asInt($this->db()->fetchOne("SELECT COUNT(*) FROM moderation_action WHERE action_type = 'puzzle_qa_entry_removed'")));

        $own = $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'My own tip.');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle-qa/' . $own . '/delete', []);
        self::assertSame('author', $this->db()->fetchOne('SELECT deleted_by FROM puzzle_qa_entry WHERE id = :id', ['id' => $own]));
    }

    public function testAMergedAwayPuzzleInAnOldLinkRedirectsToTheQuestionsPuzzle(): void
    {
        $question = $this->seed('question', PlayerFixture::PLAYER_PRIVATE, 'Moved?');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_05 . '/questions/' . $question);

        self::assertResponseStatusCodeSame(301);
        self::assertResponseRedirects('/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
    }

    public function testTheRoutedSolverGetsTheCardOnHomeUntilAnswered(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Card question?', 'language' => 'en']);
        $question = self::asText($this->db()->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question'"));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('#feed-question-' . $question);
        self::assertCount(1, $card, 'the routed solver sees the question on Home');
        self::assertStringContainsString('Card question?', $card->text());
        self::assertSame('feed-question-' . $question, $card->attr('id'), 'the card id is the question\'s, never a player id');

        // The answer's stream turns the card into its done state in place
        $this->browser->request('POST', '/en/puzzle-qa/' . $question . '/answer', ['_token' => 'csrf-token', 'text' => 'Here is how.'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('target="feed-question-' . $question . '"', (string) $this->browser->getResponse()->getContent());

        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertCount(0, $crawler->filter('#feed-question-' . $question), 'answered - the card is gone at the next load');

        $this->browser->request('GET', '/en/hub/feed/question/state?ids=' . $question);
        self::assertSame(['open' => []], json_decode((string) $this->browser->getResponse()->getContent(), true));
    }

    public function testNotNowHidesTheCardAndStopAskingSwitchesBeingAskedOff(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Not now question?', 'language' => 'en']);
        $question = self::asText($this->db()->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question'"));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->post('/en/hub/feed/question/dismiss', ['card' => 'feed-question-' . $question, 'question' => $question]);
        self::assertNotNull($this->db()->fetchOne('SELECT dismissed_at FROM puzzle_question_ask WHERE question_id = :q AND player_id = :p', ['q' => $question, 'p' => PlayerFixture::PLAYER_WITH_STRIPE]));
        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertCount(0, $crawler->filter('#feed-question-' . $question));

        $this->post('/en/hub/feed/question/stop', ['card' => 'feed-question-' . $question]);
        self::assertSame('{"questions": false}', $this->db()->fetchOne('SELECT kinds::text FROM feed_settings WHERE player_id = :p', ['p' => PlayerFixture::PLAYER_WITH_STRIPE]));

        // Customize feed's Reset never turns being asked back on (D-reset)
        $this->post('/en/hub/feed/settings/reset', []);
        self::assertSame('{"questions": false}', $this->db()->fetchOne('SELECT kinds::text FROM feed_settings WHERE player_id = :p', ['p' => PlayerFixture::PLAYER_WITH_STRIPE]));
    }

    public function testTheAppsNativeModalFormAnswersARefreshAndTheSiteModalAStream(): void
    {
        $ios = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS; MySpeedPuzzling iOS/1.0.0; build/1300; bridge-components: [button tab-links share haptic search overlay link-menu]';
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        // Turbo sends the stream Accept on every form POST - in the apps' native modal too: the page has no targets
        $this->browser->request('POST', '/en/puzzle/' . self::PUZZLE . '/tip', ['_token' => 'csrf-token', 'text' => 'From the app', 'language' => 'en', 'native_modal' => '1'], server: [
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
            'HTTP_USER_AGENT' => $ios,
        ]);
        self::assertResponseRedirects('/refresh_historical_location', 303);

        // The site modal: a stream that refreshes the section and closes the modal
        $this->browser->request('POST', '/en/puzzle/' . self::PUZZLE . '/tip', ['_token' => 'csrf-token', 'text' => 'From the web', 'language' => 'en'], server: [
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
            'HTTP_TURBO_FRAME' => 'modal-frame',
        ]);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('target="puzzle-qa"', $content);
        self::assertStringContainsString('target="modal-frame"', $content);
        self::assertStringContainsString('From the web', $content);
    }

    public function testReportAndBlockWorkByEntryButNeverOnOnesOwn(): void
    {
        $tip = $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'A tip to report.');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->browser->request('GET', '/en/report/puzzle_qa_entry/' . $tip);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Report this question, answer or tip', (string) $this->browser->getResponse()->getContent());

        // "Block this puzzler" from the entry's ⋯ (a session CSRF token, read from the page)
        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        $csrf = (string) $crawler->filter('form[action="/en/block/puzzle_qa_entry/' . $tip . '"] input[name="_token"]')->attr('value');
        $this->browser->request('POST', '/en/block/puzzle_qa_entry/' . $tip, ['_token' => $csrf, 'return' => '/en/puzzle/' . self::PUZZLE]);
        self::assertResponseRedirects('/en/puzzle/' . self::PUZZLE, 303);
        self::assertSame(1, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM user_block WHERE blocker_id = :a AND blocked_id = :b', ['a' => PlayerFixture::PLAYER_ADMIN, 'b' => PlayerFixture::PLAYER_WITH_STRIPE])));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/report/puzzle_qa_entry/' . $tip);
        self::assertResponseStatusCodeSame(404, 'never on one\'s own');
    }

    public function testABlockAfterRoutingTakesTheCardAndTheBellRowAway(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Blocked later?', 'language' => 'en']);
        $question = self::asText($this->db()->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question'"));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertCount(1, $crawler->filter('#feed-question-' . $question), 'no card before the block - no canary');

        $this->db()->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')", [
            'blocker' => PlayerFixture::PLAYER_WITH_STRIPE,
            'blocked' => PlayerFixture::PLAYER_ADMIN,
        ]);

        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertCount(0, $crawler->filter('#feed-question-' . $question));
        $this->browser->request('GET', '/en/notifications');
        self::assertStringNotContainsString('data-notification-kind="puzzle-qa"', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $path, array $fields): void
    {
        $this->browser->request('POST', $path, ['_token' => 'csrf-token', ...$fields], server: ['HTTP_ORIGIN' => 'http://localhost']);
    }

    private function seed(string $kind, string $playerId, string $text): string
    {
        $id = self::asText($this->db()->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), :kind, :puzzle, :player, 'en', :text, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ') RETURNING id::text',
            ['kind' => $kind, 'puzzle' => self::PUZZLE, 'player' => $playerId, 'text' => $text],
        ));

        return $id;
    }

    private function notifications(string $type): int
    {
        return self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM notification WHERE type = :type', ['type' => $type]));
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
