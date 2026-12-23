<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Query\GetContentReports;
use SpeedPuzzling\Web\Results\ContentReportOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ReportStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Report" on profiles, results and listings (docs/features/content-reports.md) - Apple 1.2 / Play UGC: report, block,
 * and the developer acts on reports (the moderation dashboard)
 */
final class ReportContentControllerTest extends WebTestCase
{
    private const string REPORT_PLAYER = '/en/report/player/' . PlayerFixture::PLAYER_REGULAR;

    public function testGuestsAreSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::REPORT_PLAYER);

        $this->assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testTheReportFormOpensInTheModal(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', self::REPORT_PLAYER, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#modal-frame form[data-testid="content-report-form"][data-turbo-frame="modal-frame"]'));
        // 7 with event photos on (.env.test): "Shows me without my consent" (docs/features/galleries.md §4.3)
        self::assertCount(7, $crawler->filter('input[type="radio"]'), 'a profile can be reported for its picture too');

        $crawler = $browser->request('GET', '/en/report/listing/' . SellSwapListItemFixture::SELLSWAP_01, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->assertResponseIsSuccessful();
        self::assertCount(6, $crawler->filter('input[type="radio"]'));
    }

    public function testAReportSentFromTheModalClosesItAndReachesTheModerators(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', self::REPORT_PLAYER, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $form = $crawler->filter('form[data-testid="content-report-form"]')->form();
        $browser->submit($form, [
            'content_report_form[reason]' => 'harassment',
            'content_report_form[details]' => 'Keeps sending rude messages',
        ], ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);

        $this->assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="update" target="modal-frame">', $html);

        $report = $this->pendingReportOf($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertSame('Keeps sending rude messages', $report->details);
    }

    public function testTheFullPageFormRedirectsBackOrRefusesWithoutAReason(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', self::REPORT_PLAYER . '?return=/en/hub');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[data-testid="content-report-form"]')->form();
        $browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#content_report_form_reason_error1', 'Choose a reason.');

        $crawler = $browser->request('GET', self::REPORT_PLAYER . '?return=/en/hub');
        $form = $crawler->filter('form[data-testid="content-report-form"]')->form();
        $browser->submit($form, ['content_report_form[reason]' => 'spam']);

        $this->assertResponseRedirects('/en/hub');
        $this->pendingReportOf($browser, PlayerFixture::PLAYER_REGULAR);
    }

    public function testAnotherPlayersProfileOffersReportOwnProfileDoesNot(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        $this->assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('a[data-testid="report-player"][data-turbo-frame="modal-frame"]')->count());

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="report-player"]'));
    }

    public function testAdminsSeeTheReportAndResolveIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/report/listing/' . SellSwapListItemFixture::SELLSWAP_01);
        $form = $crawler->filter('form[data-testid="content-report-form"]')->form();
        $browser->submit($form, ['content_report_form[reason]' => 'spam']);
        $this->assertResponseRedirects();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/moderation');
        $this->assertResponseIsSuccessful();
        $card = $crawler->filter('[data-testid="content-reports"] [data-testid^="content-report-"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('listing', $card->text());
        self::assertCount(1, $card->filter('form[action*="/admin/moderation/remove-listing/' . SellSwapListItemFixture::SELLSWAP_01 . '"]'));

        $resolve = $card->filter('form[action*="/content-report/"] button[value="resolved"]')->form();
        $browser->submit($resolve, ['admin_note' => 'Asked the seller to fix it']);
        $this->assertResponseRedirects();

        $crawler = $browser->request('GET', '/admin/moderation?tab=all');
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('Asked the seller to fix it', $crawler->filter('[data-testid="content-reports"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="content-reports-pending"]'));
    }

    public function testOnlyAdminsResolve(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/admin/moderation/content-report/00000000-0000-0000-0000-000000000000/resolve');

        self::assertResponseStatusCodeSame(403);
    }

    private function pendingReportOf(KernelBrowser $browser, string $playerId): ContentReportOverview
    {
        $reports = array_values(array_filter(
            $browser->getContainer()->get(GetContentReports::class)->pending(),
            static fn (ContentReportOverview $row): bool => $row->reportedPlayerId === $playerId,
        ));
        self::assertCount(1, $reports);
        self::assertSame(ReportStatus::Pending, $reports[0]->status);

        return $reports[0];
    }
}
