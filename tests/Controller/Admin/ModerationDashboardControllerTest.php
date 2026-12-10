<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\ReportContent;
use SpeedPuzzling\Web\Message\ReportConversation;
use SpeedPuzzling\Web\Query\GetReports;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ModerationActionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class ModerationDashboardControllerTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testDashboardIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/moderation');

        $this->assertResponseRedirects('/login?return=/admin/moderation');
    }

    public function testReportDetailIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/moderation/report/00000000-0000-0000-0000-000000000000');

        $this->assertResponseRedirects('/login?return=/admin/moderation/report/00000000-0000-0000-0000-000000000000');
    }

    public function testConversationLogIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/moderation/conversation/00000000-0000-0000-0000-000000000000');

        $this->assertResponseRedirects('/login?return=/admin/moderation/conversation/00000000-0000-0000-0000-000000000000');
    }

    public function testResolveReportIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/admin/moderation/report/00000000-0000-0000-0000-000000000000/resolve');

        $this->assertResponseRedirects('/login');
    }

    public function testWarnUserIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/admin/moderation/warn/00000000-0000-0000-0000-000000000000');

        $this->assertResponseRedirects('/login');
    }

    public function testMuteUserIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/admin/moderation/mute/00000000-0000-0000-0000-000000000000');

        $this->assertResponseRedirects('/login');
    }

    public function testHistoryIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/moderation/history/00000000-0000-0000-0000-000000000000');

        $this->assertResponseRedirects('/login?return=/admin/moderation/history/00000000-0000-0000-0000-000000000000');
    }

    public function testHistoryShowsActionsOfADeletedAdmin(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // What the ON DELETE SET NULL leaves behind once the acting admin deleted their account
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE moderation_action SET admin_id = NULL WHERE id = :id',
            ['id' => ModerationActionFixture::ACTION_WARNING],
        );

        $crawler = $browser->request('GET', '/admin/moderation/history/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('First warning for inappropriate behavior', $crawler->filter('table')->text());
        self::assertStringContainsString('Deleted user', $crawler->filter('table')->text());
    }

    /**
     * A chat report stays on the dashboard and its detail page (the e-mail links there) when either side of the chat
     * deleted the account
     */
    public function testChatReportsOfADeletedAccountAreListedAndOpen(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $messageBus = $browser->getContainer()->get(MessageBusInterface::class);

        // CONVERSATION_PENDING: PLAYER_WITH_STRIPE -> PLAYER_REGULAR; REPORT_PENDING was written by PLAYER_REGULAR
        $messageBus->dispatch(new ReportConversation(
            reporterId: PlayerFixture::PLAYER_WITH_STRIPE,
            conversationId: ConversationFixture::CONVERSATION_PENDING,
            reason: 'Reported before they left',
        ));
        $messageBus->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        $crawler = $browser->request('GET', '/admin/moderation');
        $this->assertResponseIsSuccessful();
        $table = $crawler->filter('table')->text();
        self::assertStringContainsString('Reported before they left', $table);
        self::assertStringContainsString('Inappropriate messages', $table, 'the deleted player\'s own report');

        $reportId = null;
        foreach ($browser->getContainer()->get(GetReports::class)->pending() as $report) {
            if ($report->reason === 'Reported before they left') {
                $reportId = $report->reportId;
            }
        }
        self::assertNotNull($reportId);

        $crawler = $browser->request('GET', '/admin/moderation/report/' . $reportId);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('(deleted account)', $crawler->text());
        self::assertCount(0, $crawler->filter('form[action*="/admin/moderation/warn/"]'), 'nobody left to warn');

        $browser->request('GET', '/admin/moderation/report/' . ConversationReportFixture::REPORT_PENDING);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('Deleted account', (string) $browser->getResponse()->getContent());
    }

    /**
     * A reported comment on a result (docs/features/home-feed/phase-4-comments.md, content-reports.md): the dashboard
     * shows the reporter's copy of the text and a "Remove comment" form for that comment carrying the report; Remove
     * soft-deletes it as the moderators', logs it on the author's history and comes back to the dashboard
     */
    public function testAReportedCommentIsListedAndRemovedFromTheDashboard(): void
    {
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', true);
        $browser = self::createClient();
        $database = $browser->getContainer()->get(Connection::class);

        // PLAYER_WITH_STRIPE's comment on PLAYER_WITH_FAVORITES's public result, reported by PLAYER_REGULAR
        $commentId = Uuid::uuid7()->toString();
        $database->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . ')',
            ['id' => $commentId, 'time' => PuzzleSolvingTimeFixture::TIME_18, 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'content' => 'A rude remark about the puzzler'],
        );
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_REGULAR,
            subjectType: ReportedContentType::ResultComment,
            subjectId: $commentId,
            reason: ContentReportReason::Harassment,
            details: 'Not nice',
        ));
        $reportId = $database->fetchOne(
            "SELECT id::text FROM content_report WHERE subject_type = 'result_comment' AND subject_id = :id",
            ['id' => $commentId],
        );
        self::assertIsString($reportId);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/moderation');
        $this->assertResponseIsSuccessful();

        $card = $crawler->filter('[data-testid="content-report-' . $reportId . '"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('A rude remark about the puzzler', $card->text());
        self::assertStringContainsString('Not nice', $card->text());

        $button = $card->filter('[data-testid="remove-result-comment"]');
        self::assertCount(1, $button);
        $form = $button->form();
        self::assertStringEndsWith('/admin/result-comment/' . $commentId . '/remove', $form->getUri());
        self::assertSame($reportId, $form->getValues()['report']);

        $browser->submit($form);
        $this->assertResponseRedirects();
        self::assertStringContainsString('/admin/moderation', (string) $browser->getResponse()->headers->get('Location'));

        self::assertSame('moderator', $database->fetchOne('SELECT deleted_by FROM result_comment WHERE id = :id', ['id' => $commentId]));
        self::assertSame(1, $database->fetchOne(
            "SELECT COUNT(*) FROM moderation_action WHERE target_player_id = :player AND action_type = 'result_comment_removed' AND reason LIKE :report",
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'report' => '%' . $reportId . '%'],
        ));
    }

    /**
     * A reported question, answer or tip (docs/features/home-feed/phase-5-puzzle-qa.md): the report keeps the text, the
     * dashboard offers "Remove entry" carrying the report; Remove soft-deletes it and logs it on the author's history
     */
    public function testAReportedPuzzleQaEntryIsListedAndRemovedFromTheDashboard(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = self::createClient();
        $database = $browser->getContainer()->get(Connection::class);

        $entryId = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at) VALUES (:id, 'tip', '018d0003-0000-0000-0000-000000000007', :player, 'en', 'A rude tip about the puzzle', " . TestClock::SQL_NOW . ')',
            ['id' => $entryId, 'player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_REGULAR,
            subjectType: ReportedContentType::PuzzleQaEntry,
            subjectId: $entryId,
            reason: ContentReportReason::Harassment,
            details: 'Not nice',
        ));
        $reportId = $database->fetchOne(
            "SELECT id::text FROM content_report WHERE subject_type = 'puzzle_qa_entry' AND subject_id = :id",
            ['id' => $entryId],
        );
        self::assertIsString($reportId);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/moderation');
        $this->assertResponseIsSuccessful();

        $card = $crawler->filter('[data-testid="content-report-' . $reportId . '"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('A rude tip about the puzzle', $card->text());

        $button = $card->filter('[data-testid="remove-puzzle-qa-entry"]');
        self::assertCount(1, $button);
        $browser->submit($button->form());
        $this->assertResponseRedirects();

        self::assertSame('moderator', $database->fetchOne('SELECT deleted_by FROM puzzle_qa_entry WHERE id = :id', ['id' => $entryId]));
        self::assertSame(1, $database->fetchOne(
            "SELECT COUNT(*) FROM moderation_action WHERE target_player_id = :player AND action_type = 'puzzle_qa_entry_removed' AND reason LIKE :report",
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'report' => '%' . $reportId . '%'],
        ));
    }
}
