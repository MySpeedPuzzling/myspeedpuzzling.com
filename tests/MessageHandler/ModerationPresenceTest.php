<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\LeaveModerationItem;
use SpeedPuzzling\Web\Message\RecordModerationPresence;
use SpeedPuzzling\Web\Message\RejectPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Who has a review item open (docs/features/moderation-presence.md), and the later of two decisions of one merge
 * request refused instead of overwriting the first.
 */
final class ModerationPresenceTest extends KernelTestCase
{
    private const string CHANGE_REQUEST = PuzzleReportFixture::CHANGE_REQUEST_PENDING;

    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
    }

    public function testTheOthersAreThoseWhoHaveTheItemOpenNow(): void
    {
        $this->beat(PlayerFixture::PLAYER_REGULAR, self::CHANGE_REQUEST);
        $this->beat(PlayerFixture::PLAYER_REGULAR, self::CHANGE_REQUEST);
        $this->beat(PlayerFixture::PLAYER_PRIVATE, self::CHANGE_REQUEST);

        self::assertSame(2, $this->rowCount(), 'One row per reviewer and item, however often it beats');

        $presence = self::getContainer()->get(GetModerationPresence::class);
        // Never the viewer themselves, by name
        self::assertSame(['Jane Smith', PlayerFixture::PLAYER_REGULAR_NAME], $presence->othersOn(EscalationSubject::ChangeRequest, self::CHANGE_REQUEST, PlayerFixture::PLAYER_ADMIN));
        self::assertSame(['Jane Smith'], $presence->othersOn(EscalationSubject::ChangeRequest, self::CHANGE_REQUEST, PlayerFixture::PLAYER_REGULAR));
        self::assertSame([], $presence->othersOn(EscalationSubject::MergeRequest, self::CHANGE_REQUEST, PlayerFixture::PLAYER_ADMIN), 'Another kind of item');
        self::assertSame(
            [strtolower(self::CHANGE_REQUEST) => ['Jane Smith', PlayerFixture::PLAYER_REGULAR_NAME]],
            $presence->othersOnEach(EscalationSubject::ChangeRequest, [self::CHANGE_REQUEST, PuzzleReportFixture::CHANGE_REQUEST_WITH_IMAGE], PlayerFixture::PLAYER_ADMIN),
        );

        // Leaving removes the reviewer at once
        $this->messageBus->dispatch(new LeaveModerationItem(EscalationSubject::ChangeRequest, self::CHANGE_REQUEST, PlayerFixture::PLAYER_PRIVATE));
        self::assertSame([PlayerFixture::PLAYER_REGULAR_NAME], $presence->othersOn(EscalationSubject::ChangeRequest, self::CHANGE_REQUEST, PlayerFixture::PLAYER_ADMIN));

        // A page that stopped beating (closed, idle) no longer counts after ACTIVE_SECONDS
        $this->clock()->modify('+' . (GetModerationPresence::ACTIVE_SECONDS + 1) . ' seconds');
        self::assertSame([], $presence->othersOn(EscalationSubject::ChangeRequest, self::CHANGE_REQUEST, PlayerFixture::PLAYER_ADMIN));
    }

    public function testARowLeftBehindIsDeletedByTheReviewersNextHeartbeat(): void
    {
        $this->beat(PlayerFixture::PLAYER_REGULAR, self::CHANGE_REQUEST);
        $this->beat(PlayerFixture::PLAYER_PRIVATE, self::CHANGE_REQUEST);
        $this->clock()->modify('+2 days');

        $this->beat(PlayerFixture::PLAYER_REGULAR, PuzzleReportFixture::MERGE_REQUEST_PENDING);

        // Only the reviewer's own old row - Jane's stays until her next heartbeat
        self::assertSame(2, $this->rowCount());
        self::assertSame(0, $this->rowCount(
            'WHERE player_id = :player AND subject_id = :item',
            ['player' => PlayerFixture::PLAYER_REGULAR, 'item' => self::CHANGE_REQUEST],
        ));
    }

    public function testALateRejectionOfAMergeRequestIsRefused(): void
    {
        $this->reject('Not the same puzzle');

        try {
            $this->reject('Different pictures');
            self::fail('A decided merge request was rejected again');
        } catch (PuzzleMergeRequestAlreadyReviewed | HandlerFailedException $exception) {
            self::assertInstanceOf(PuzzleMergeRequestAlreadyReviewed::class, $exception instanceof HandlerFailedException ? $exception->getPrevious() : $exception);
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $mergeRequest = self::getContainer()->get(PuzzleMergeRequestRepository::class)->get(PuzzleReportFixture::MERGE_REQUEST_PENDING);
        self::assertSame(PuzzleReportStatus::Rejected, $mergeRequest->status);
        self::assertSame('Not the same puzzle', $mergeRequest->rejectionReason);
    }

    public function testALateApprovalOfARejectedMergeRequestIsRefused(): void
    {
        $this->reject('Not the same puzzle');

        $this->expectException(PuzzleMergeRequestAlreadyReviewed::class);

        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: PuzzleReportFixture::MERGE_REQUEST_PENDING,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_01,
            mergedName: 'Merged',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: null,
            selectedImagePuzzleId: null,
        ));
    }

    public function testEveryDecisionOfOneMergeRequestHoldsTheRequestsLock(): void
    {
        $approval = new ApprovePuzzleMergeRequest(
            mergeRequestId: PuzzleReportFixture::MERGE_REQUEST_PENDING,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_02,
            mergedName: 'Merged',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: null,
            selectedImagePuzzleId: null,
        );
        $rejection = new RejectPuzzleMergeRequest(PuzzleReportFixture::MERGE_REQUEST_PENDING, PlayerFixture::PLAYER_ADMIN, 'No');

        // Two reviewers picking different survivors lock different puzzles - the request's own key keeps them apart
        self::assertContains($rejection->lockKey(), $approval->moreLockKeys());
    }

    private function beat(string $playerId, string $subjectId): void
    {
        $subject = $subjectId === PuzzleReportFixture::MERGE_REQUEST_PENDING ? EscalationSubject::MergeRequest : EscalationSubject::ChangeRequest;
        $this->messageBus->dispatch(new RecordModerationPresence($subject, $subjectId, $playerId));
    }

    private function reject(string $reason): void
    {
        $this->messageBus->dispatch(new RejectPuzzleMergeRequest(PuzzleReportFixture::MERGE_REQUEST_PENDING, PlayerFixture::PLAYER_ADMIN, $reason));
    }

    /**
     * @param array<string, string> $parameters
     */
    private function rowCount(string $where = '', array $parameters = []): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM moderation_presence ' . $where, $parameters);
        self::assertIsInt($count);

        return $count;
    }

    private function clock(): MockClock
    {
        /** @var MockClock $clock the test environment's clock (config/services_test.php) */
        $clock = self::getContainer()->get('clock');

        return $clock;
    }
}
