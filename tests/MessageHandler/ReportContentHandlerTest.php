<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Exceptions\ReportedContentNotFound;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\ReportContent;
use SpeedPuzzling\Web\Message\ResolveContentReport;
use SpeedPuzzling\Web\Query\GetContentReports;
use SpeedPuzzling\Web\Results\ContentReportOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class ReportContentHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private GetContentReports $getContentReports;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->getContentReports = $container->get(GetContentReports::class);
    }

    public function testReportingAPlayerKeepsACopyOfTheProfileAndTellsTheModerators(): void
    {
        $this->messageBus->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_WITH_FAVORITES,
            subjectType: ReportedContentType::Player,
            subjectId: PlayerFixture::PLAYER_REGULAR,
            reason: ContentReportReason::Offensive,
            details: '  Rude bio  ',
        ));

        $report = $this->only(ReportedContentType::Player, PlayerFixture::PLAYER_REGULAR);
        self::assertSame(ReportStatus::Pending, $report->status);
        self::assertSame(ContentReportReason::Offensive, $report->reason);
        self::assertSame('Rude bio', $report->details);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $report->reportedPlayerId);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $report->contentSnapshot);
        self::assertQueuedEmailCount(1);
    }

    public function testTheSameReportTwiceWhileItWaitsIsOneReport(): void
    {
        for ($i = 0; $i < 2; $i++) {
            $this->messageBus->dispatch(new ReportContent(
                reporterId: PlayerFixture::PLAYER_WITH_FAVORITES,
                subjectType: ReportedContentType::Player,
                subjectId: PlayerFixture::PLAYER_REGULAR,
                reason: ContentReportReason::Spam,
                details: null,
            ));
        }

        $this->only(ReportedContentType::Player, PlayerFixture::PLAYER_REGULAR);
        self::assertQueuedEmailCount(1);
    }

    public function testAResultIsReportedAgainstWhoeverTrackedIt(): void
    {
        $this->messageBus->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_WITH_FAVORITES,
            subjectType: ReportedContentType::Result,
            subjectId: PuzzleSolvingTimeFixture::TIME_01,
            reason: ContentReportReason::Harassment,
            details: null,
        ));

        $report = $this->only(ReportedContentType::Result, PuzzleSolvingTimeFixture::TIME_01);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $report->reportedPlayerId);
        self::assertStringContainsString('Time (seconds): 1800', $report->contentSnapshot);
    }

    public function testAListingIsReportedAgainstItsSeller(): void
    {
        $this->messageBus->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_REGULAR,
            subjectType: ReportedContentType::Listing,
            subjectId: SellSwapListItemFixture::SELLSWAP_01,
            reason: ContentReportReason::Spam,
            details: null,
        ));

        $report = $this->only(ReportedContentType::Listing, SellSwapListItemFixture::SELLSWAP_01);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $report->reportedPlayerId);
        self::assertStringContainsString('Seller:', $report->contentSnapshot);
    }

    public function testNobodyReportsTheirOwnProfile(): void
    {
        $this->expectException(ReportedContentNotFound::class);

        $this->messageBus->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_REGULAR,
            subjectType: ReportedContentType::Player,
            subjectId: PlayerFixture::PLAYER_REGULAR,
            reason: ContentReportReason::Other,
            details: null,
        ));
    }

    public function testNobodyReportsTheirOwnResult(): void
    {
        $this->expectException(ReportedContentNotFound::class);

        $this->messageBus->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_REGULAR,
            subjectType: ReportedContentType::Result,
            subjectId: PuzzleSolvingTimeFixture::TIME_01,
            reason: ContentReportReason::Other,
            details: null,
        ));
    }

    public function testAListingThatIsGoneCannotBeReported(): void
    {
        $this->expectException(ReportedContentNotFound::class);

        $this->messageBus->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_REGULAR,
            subjectType: ReportedContentType::Listing,
            subjectId: '018d000b-0000-0000-0000-00000000ffff',
            reason: ContentReportReason::Spam,
            details: null,
        ));
    }

    public function testAnAdminResolvesAReport(): void
    {
        $this->messageBus->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_WITH_FAVORITES,
            subjectType: ReportedContentType::Player,
            subjectId: PlayerFixture::PLAYER_REGULAR,
            reason: ContentReportReason::Impersonation,
            details: null,
        ));
        $report = $this->only(ReportedContentType::Player, PlayerFixture::PLAYER_REGULAR);

        $this->messageBus->dispatch(new ResolveContentReport(
            reportId: $report->reportId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            status: ReportStatus::Dismissed,
            adminNote: 'Not impersonation',
        ));

        self::assertSame([], $this->getContentReports->pending());
        $resolved = array_values(array_filter(
            $this->getContentReports->all(),
            static fn (ContentReportOverview $row): bool => $row->reportId === $report->reportId,
        ));
        self::assertCount(1, $resolved);
        self::assertSame(ReportStatus::Dismissed, $resolved[0]->status);
        self::assertSame('Not impersonation', $resolved[0]->adminNote);
        self::assertNotNull($resolved[0]->resolvedAt);
    }

    /**
     * Jan 2026-12-02: reports ABOUT a player stay when the player deletes the account (safety, repeat offenders) - only
     * the link to the account goes; the player's own reports stay without their reporter
     */
    public function testDeletingAnAccountKeepsTheReportsAboutItWithoutTheLinkAndTheirOwnReportsAnonymous(): void
    {
        $this->messageBus->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_WITH_FAVORITES,
            subjectType: ReportedContentType::Player,
            subjectId: PlayerFixture::PLAYER_REGULAR,
            reason: ContentReportReason::Offensive,
            details: 'Rude bio',
        ));
        $this->messageBus->dispatch(new ReportContent(
            reporterId: PlayerFixture::PLAYER_REGULAR,
            subjectType: ReportedContentType::Listing,
            subjectId: SellSwapListItemFixture::SELLSWAP_01,
            reason: ContentReportReason::Spam,
            details: null,
        ));

        $this->messageBus->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        $about = $this->only(ReportedContentType::Player, PlayerFixture::PLAYER_REGULAR);
        self::assertNull($about->reportedPlayerId, 'the link to the deleted account goes');
        self::assertSame(ContentReportReason::Offensive, $about->reason);
        self::assertSame('Rude bio', $about->details);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $about->contentSnapshot, 'what was reported stays on record');
        self::assertNotNull($about->reporterCode, 'the reporter is untouched');

        $listing = $this->only(ReportedContentType::Listing, SellSwapListItemFixture::SELLSWAP_01);
        self::assertNull($listing->reporterCode);
    }

    private function only(ReportedContentType $type, string $subjectId): ContentReportOverview
    {
        $reports = array_values(array_filter(
            $this->getContentReports->pending(),
            static fn (ContentReportOverview $row): bool => $row->subjectType === $type && $row->subjectId === $subjectId,
        ));
        self::assertCount(1, $reports);

        return $reports[0];
    }
}
