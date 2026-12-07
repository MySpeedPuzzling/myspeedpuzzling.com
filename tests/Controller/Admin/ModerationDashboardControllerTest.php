<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\ReportConversation;
use SpeedPuzzling\Web\Query\GetReports;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ModerationActionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class ModerationDashboardControllerTest extends WebTestCase
{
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
}
