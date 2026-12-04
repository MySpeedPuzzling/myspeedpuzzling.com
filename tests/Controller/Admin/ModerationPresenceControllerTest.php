<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Message\RejectPuzzleMergeRequest;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Anna has this open right now" (docs/features/moderation-presence.md): a review page beats while open; the others see
 * the name on the item and in its queue, and a page left open learns who decided the item meanwhile. A decision sent
 * after somebody else's is refused, saying who decided it and when.
 */
final class ModerationPresenceControllerTest extends WebTestCase
{
    private const string MODERATOR = PlayerFixture::PLAYER_REGULAR;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(self::MODERATOR));
    }

    public function testTheOthersSeeWhoHasAChangeRequestOpen(): void
    {
        $detail = '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING;

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $heartbeat = $this->heartbeatOf($this->browser->request('GET', $detail));
        self::assertSame($detail . '/presence', $heartbeat['url']);

        // Nobody else has it open - the answer shows nothing
        $answer = $this->beat($heartbeat);
        self::assertCount(0, $answer->filter('[data-role="others-here"]'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', $detail);
        self::assertStringContainsString(
            PlayerFixture::PLAYER_REGULAR_NAME . ' has this open right now',
            $page->filter('[data-role="others-here"]')->text(),
        );

        // ... and in the queue, on the item's row
        $list = $this->browser->request('GET', '/admin/puzzle-change-requests');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $list->filter('a[href="' . $detail . '"] [data-role="presence-badge"]')->text());

        // The admin's own heartbeat answers with the moderator too
        self::assertCount(1, $this->beat($this->heartbeatOf($page))->filter('[data-role="others-here"]'));

        // The moderator leaves the page - gone at once
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $this->browser->request('POST', $heartbeat['url'], ['_token' => $heartbeat['token'], 'leave' => '1']);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertCount(0, $this->browser->request('GET', $detail)->filter('[data-role="others-here"]'));
    }

    public function testAnOpenPageLearnsWhoDecidedTheItemMeanwhile(): void
    {
        $detail = '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING;

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $heartbeat = $this->heartbeatOf($this->browser->request('GET', $detail));
        $this->beat($heartbeat);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RejectPuzzleMergeRequest(
            PuzzleReportFixture::MERGE_REQUEST_PENDING,
            PlayerFixture::PLAYER_ADMIN,
            'Two editions, not one puzzle',
        ));

        $answer = $this->beat($heartbeat);
        self::assertCount(1, $answer->filter('[data-final]'), 'The page stops beating');
        self::assertStringContainsString('Admin User rejected this', $answer->filter('[data-role="decided-meanwhile"]')->text());
    }

    public function testALateMergeRejectionSaysWhoDecidedFirst(): void
    {
        $detail = '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING;

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('POST', $detail . '/reject', ['rejection_reason' => 'Two editions, not one puzzle']);
        self::assertResponseRedirects('/admin/puzzle-merge-requests');

        // The moderator had the page open and rejects too
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $this->browser->request('POST', $detail . '/reject', ['rejection_reason' => 'Different pictures']);
        self::assertResponseRedirects($detail);
        $page = $this->browser->followRedirect();
        self::assertStringContainsString('Admin User rejected this', $page->text());
        self::assertStringContainsString('Your rejection was not saved.', $page->text());

        $mergeRequest = self::getContainer()->get(PuzzleMergeRequestRepository::class)->get(PuzzleReportFixture::MERGE_REQUEST_PENDING);
        self::assertSame('Two editions, not one puzzle', $mergeRequest->rejectionReason);
    }

    public function testAReviewSentAfterSomebodyDecidedTheRequestSaysWho(): void
    {
        $detail = '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING;

        // The moderator has the review open ...
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $form = $this->browser->request('GET', $detail)->selectButton('Approve and save')->form();

        // ... the admin rejects it meanwhile ...
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('POST', $detail . '/reject', ['rejection_reason' => 'Not on the box']);

        // ... and the moderator's approval is refused with a redirect (Turbo drops a 200), saying who decided it
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $this->browser->submit($form);
        self::assertResponseRedirects($detail, Response::HTTP_SEE_OTHER);
        $page = $this->browser->followRedirect();
        self::assertStringContainsString('Admin User rejected this', $page->text());
        self::assertStringContainsString('Your review was not saved.', $page->text());
    }

    public function testTheNewPuzzlePageBeatsToo(): void
    {
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $heartbeat = $this->heartbeatOf($this->browser->request('GET', '/admin/puzzle-approvals/' . PuzzleFixture::PUZZLE_UNAPPROVED));

        $this->beat($heartbeat);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $list = $this->browser->request('GET', '/admin/puzzle-approvals');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $list->filter('[data-role="presence-badge"]')->text());
    }

    public function testAnItemTheReviewerCannotOpenIsNotFound(): void
    {
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $heartbeat = $this->heartbeatOf($this->browser->request('GET', '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING));

        $this->browser->request('POST', '/admin/puzzle-change-requests/018e0000-0000-0000-0000-0000000000ff/presence', ['_token' => $heartbeat['token']]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // Without the page's token nothing is recorded
        $this->browser->request('POST', $heartbeat['url'], ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * @return array{url: string, token: string}
     */
    private function heartbeatOf(Crawler $page): array
    {
        self::assertResponseIsSuccessful();
        $wrapper = $page->filter('[data-controller="moderation-presence"]');
        self::assertCount(1, $wrapper);

        return [
            'url' => (string) $wrapper->attr('data-moderation-presence-url-value'),
            'token' => (string) $wrapper->attr('data-moderation-presence-token-value'),
        ];
    }

    /**
     * @param array{url: string, token: string} $heartbeat
     */
    private function beat(array $heartbeat): Crawler
    {
        $crawler = $this->browser->request('POST', $heartbeat['url'], ['_token' => $heartbeat['token']]);
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
