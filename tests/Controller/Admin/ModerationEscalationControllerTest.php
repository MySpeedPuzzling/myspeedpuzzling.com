<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Repository\SuspiciousTimeNoticeRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SuspiciousTimesFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\SuspiciousTimeResponse;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Not sure" on the review pages (docs/features/moderation-escalation.md): a moderator passes an item to the team from
 * its page; it stays in its queue marked "With the team", read-only for moderators; an admin decides it or hands it
 * back with a note, and "Passed to the team" lists all of it.
 */
final class ModerationEscalationControllerTest extends WebTestCase
{
    private const string MODERATOR = PlayerFixture::PLAYER_REGULAR;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(self::MODERATOR));
    }

    public function testAModeratorPassesAChangeRequestOnAndCanNoLongerDecideIt(): void
    {
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $detail = '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING;

        $crawler = $this->browser->request('GET', $detail);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-role="not-sure"]'));

        $this->submitNotSure($crawler, 'Both boxes have the same EAN but different pictures');
        self::assertResponseRedirects($detail);

        $crawler = $this->browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-role="with-the-team"]'));
        self::assertStringContainsString('Both boxes have the same EAN but different pictures', $crawler->filter('[data-role="with-the-team"]')->text());
        self::assertCount(1, $crawler->filter('fieldset[disabled][data-role="locked-review"]'));
        self::assertCount(0, $crawler->filter('[data-role="not-sure"]'));
        self::assertCount(0, $crawler->filter('button[data-bs-target="#rejectModal"]'));

        // Still in the queue, marked
        $list = $this->browser->request('GET', '/admin/puzzle-change-requests');
        self::assertGreaterThan(0, $list->filter('a[href="' . $detail . '"] [data-role="with-the-team-badge"]')->count());

        // A decision sent anyway is refused, nothing changes
        $this->browser->request('POST', $detail . '/reject', ['rejection_reason' => 'Not the same']);
        self::assertResponseRedirects($detail);
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('only an admin decides it now', $crawler->text());
        self::assertCount(1, $crawler->filter('[data-role="with-the-team-badge"]'));

        // "Passed to the team" lists it for the moderators too, without the admin's tools
        $page = $this->browser->request('GET', '/admin/escalations');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Both boxes have the same EAN but different pictures', $page->text());
        self::assertCount(0, $page->filter('form[action$="/return"]'));
    }

    public function testAnAdminHandsItBackWithANote(): void
    {
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $detail = '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING;
        $this->submitNotSure($this->browser->request('GET', $detail), null);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', $detail);
        // The admin decides as usual - the form is there - and sees what the moderator passed on
        self::assertCount(1, $crawler->filter('[data-role="with-the-team"]'));
        self::assertGreaterThan(0, $crawler->filter('button[data-bs-target="#rejectModal"]')->count());

        $page = $this->browser->request('GET', '/admin/escalations');
        $returnForm = $page->filter('form[action$="/return"]')->first();
        self::assertCount(1, $returnForm);
        $this->browser->request('POST', (string) $returnForm->attr('action'), [
            '_token' => $returnForm->filter('input[name="_token"]')->attr('value'),
            'return' => '/admin/escalations',
            'note' => 'Different editions - reject it kindly.',
        ]);
        self::assertResponseRedirects('/admin/escalations');

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $crawler = $this->browser->request('GET', $detail);
        self::assertCount(1, $crawler->filter('[data-role="back-from-the-team"]'));
        self::assertStringContainsString('Different editions - reject it kindly.', $crawler->text());
        // Back with the moderators: decidable again, and "Not sure" may be pressed again
        self::assertCount(0, $crawler->filter('[data-role="with-the-team"]'));
        self::assertGreaterThan(0, $crawler->filter('[data-role="not-sure"]')->count());
    }

    public function testANewPuzzleWithTheTeamIsNeitherApprovedNorMergedByAModerator(): void
    {
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $detail = '/admin/puzzle-approvals/' . PuzzleFixture::PUZZLE_UNAPPROVED;
        $this->submitNotSure($this->browser->request('GET', $detail), 'Is this the 2019 edition?');

        $crawler = $this->browser->request('GET', $detail);
        self::assertCount(1, $crawler->filter('fieldset[disabled][data-role="locked-review"]'));

        $mergeForm = $crawler->filter('form[action$="/merge"]')->first();
        $this->browser->request('POST', '/admin/puzzle-approvals/' . PuzzleFixture::PUZZLE_UNAPPROVED . '/merge', [
            '_token' => $mergeForm->filter('input[name="_token"]')->attr('value'),
            'target_puzzle' => PuzzleFixture::PUZZLE_500_01,
        ]);
        self::assertResponseRedirects($detail);
        self::assertStringContainsString('only an admin decides it now', $this->browser->followRedirect()->text());
    }

    public function testATimeCaseIsPassedOnFromItsCard(): void
    {
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $crawler = $this->browser->request('GET', '/admin/time-verification');
        $card = $crawler->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST);
        self::assertCount(1, $card);
        $this->submitNotSure($card, 'Could be a real record');
        self::assertResponseRedirects('/admin/time-verification');

        $card = $this->browser->followRedirect()->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST);
        self::assertCount(1, $card->filter('[data-role="with-the-team"]'));
        self::assertCount(0, $card->filter('form[action$="/mark"]'));

        // The team page links straight to the one case
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $single = $this->browser->request('GET', '/admin/time-verification?case=' . SuspiciousTimesFixture::CASE_PENDING_FAST);
        self::assertCount(1, $single->filter('[data-testid="time-verification-case"]'));
        self::assertCount(1, $single->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_FAST . ' form[action$="/mark"]'));

        $escalation = self::getContainer()->get(GetModerationEscalations::class)->latestOf(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_PENDING_FAST);
        self::assertNotNull($escalation);
        self::assertTrue($escalation->isOpen());
    }

    public function testAPlayersReplyIsPassedOnFromItsCard(): void
    {
        $notice = self::getContainer()->get(SuspiciousTimeNoticeRepository::class)->get(SuspiciousTimesFixture::NOTICE_MARKED);
        $notice->respond(SuspiciousTimeResponse::SaysCorrect, 'I timed it twice.', self::getContainer()->get(ClockInterface::class)->now());
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $cardId = '#case-' . SuspiciousTimesFixture::CASE_MARKED;

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        // Only where the reply is answered
        self::assertCount(0, $this->browser->request('GET', '/admin/time-verification?tab=marked')->filter($cardId . ' [data-role="not-sure"]'));
        $card = $this->browser->request('GET', '/admin/time-verification?tab=replied')->filter($cardId);
        self::assertCount(1, $card->filter('[data-role="not-sure"]'));
        $this->submitNotSure($card, 'He may be right');
        self::assertResponseRedirects('/admin/time-verification?tab=replied');

        // Still on the tab with the reply, read-only for moderators - on "Needs verification" as well
        foreach (['replied', 'marked'] as $tab) {
            $card = $this->browser->request('GET', '/admin/time-verification?tab=' . $tab)->filter($cardId);
            self::assertStringContainsString('He may be right', $card->filter('[data-role="with-the-team"]')->text());
            self::assertStringContainsString('I timed it twice.', $card->text());
            self::assertCount(0, $card->filter('form'));
        }

        // The team's list opens the one case with the reply and both answers
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $list = $this->browser->request('GET', '/admin/escalations');
        $link = $list->filter('a.btn-primary[href="/admin/time-verification?case=' . SuspiciousTimesFixture::CASE_MARKED . '"]');
        self::assertCount(1, $link);
        $card = $this->browser->click($link->link())->filter($cardId);
        self::assertStringContainsString('He may be right', $card->text());
        self::assertStringContainsString('I timed it twice.', $card->text());
        self::assertCount(1, $card->filter('form[action$="/keep"]'));
        self::assertCount(1, $card->filter('form[action$="/trust"]'));
        self::assertCount(0, $card->filter('[data-role="not-sure"]'));
    }

    public function testAModeratorOpensOnlyACasePassedToTheTeamOnItsOwn(): void
    {
        // A case is read by its id there, without the queue's filters - only one passed to the team opens on its own
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $crawler = $this->browser->request('GET', '/admin/time-verification?case=' . SuspiciousTimesFixture::CASE_MARKED);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="time-verification-only-case"]'));
    }

    public function testAnAdminHasNoNotSure(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-role="not-sure"]'));
    }

    public function testAModeratorCannotHandItBack(): void
    {
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $this->submitNotSure($this->browser->request('GET', '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING), null);
        $escalation = self::getContainer()->get(GetModerationEscalations::class)->latestOf(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        self::assertNotNull($escalation);

        $this->browser->request('POST', '/admin/escalations/' . $escalation->escalationId . '/return', ['note' => 'Mine']);
        self::assertResponseStatusCodeSame(403);
    }

    private function submitNotSure(Crawler $page, null|string $note): void
    {
        $form = $page->filter('form[action$="/not-sure"]')->first();
        self::assertCount(1, $form, 'The "Not sure" form is on the page');

        $fields = ['_token' => (string) $form->filter('input[name="_token"]')->attr('value')];
        $return = $form->filter('input[name="return"]');

        if ($return->count() > 0) {
            $fields['return'] = (string) $return->attr('value');
        }

        if ($note !== null) {
            $fields['note'] = $note;
        }

        $this->browser->request('POST', (string) $form->attr('action'), $fields);
    }
}
