<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\GuestLinkNotPossible;
use SpeedPuzzling\Web\Exceptions\GuestLinkRequestNotFound;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AnswerGuestLink;
use SpeedPuzzling\Web\Message\ClaimGuestPlace;
use SpeedPuzzling\Web\Message\RequestGuestLink;
use SpeedPuzzling\Web\Query\GetGuestClaims;
use SpeedPuzzling\Web\Query\GetGuestLinkRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "That guest was me" (docs/features/pairs-and-teams/guest-claims.md): the player asks the member who saved the
 * results, the member confirms, and each solve both saved stays once.
 */
final class GuestClaimTest extends KernelTestCase
{
    // Sarah saves results with a guest "Michael"; Michael Johnson has an account
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string MEMBER_USER_ID = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string PLAYER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string PLAYER_USER_ID = PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheMemberIsAskedAndNothingChangesUntilTheyConfirm(): void
    {
        $pairTime = $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:00:00');

        $requestId = $this->claim('g:michael');

        self::assertSame(['Michael'], $this->guestNamesOf($pairTime));
        self::assertSame(
            [['player_id' => self::MEMBER, 'actor_player_id' => self::PLAYER, 'type' => 'GuestClaimRequested']],
            $this->database->fetchAllAssociative('SELECT player_id, actor_player_id, type FROM notification WHERE target_guest_link_request_id = :id', ['id' => $requestId]),
        );

        // The member sees the question as theirs to answer; the claimant cannot answer it
        $detail = self::getContainer()->get(GetGuestLinkRequests::class)->forAnswerer($requestId, self::MEMBER);
        self::assertTrue($detail->isClaim());
        self::assertSame(self::PLAYER, $detail->askerId);

        try {
            self::getContainer()->get(GetGuestLinkRequests::class)->forAnswerer($requestId, self::PLAYER);
            self::fail('The claimant saw their own claim as a question to answer');
        } catch (GuestLinkRequestNotFound) {
        }

        $this->expectException(GuestLinkRequestNotFound::class);
        $this->messageBus->dispatch(new AnswerGuestLink($requestId, self::PLAYER, true));
    }

    public function testConfirmedClaimKeepsEachSolveOnceAndOnlyCopiesWithNothingOfTheirOwnGo(): void
    {
        $pairA = $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:00:00', PuzzleFixture::PUZZLE_1500_01);
        $pairB = $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:20:00', PuzzleFixture::PUZZLE_1000_01);
        $pairC = $this->addTime(self::MEMBER_USER_ID, ['Michael'], '00:40:00', PuzzleFixture::PUZZLE_500_01);

        // Michael saved the same solves himself, a few seconds apart (two clocks)
        $plainCopy = $this->addTime(self::PLAYER_USER_ID, [], '01:00:04', PuzzleFixture::PUZZLE_1500_01);
        $copyWithComment = $this->addTime(self::PLAYER_USER_ID, [], '01:19:58', PuzzleFixture::PUZZLE_1000_01, comment: 'Our best one');
        // A friend applauded this one, and that one is his first try while the pair result is not: both are his to decide
        $pairD = $this->addTime(self::MEMBER_USER_ID, ['Michael'], '00:30:00', PuzzleFixture::PUZZLE_500_02);
        $applaudedCopy = $this->addTime(self::PLAYER_USER_ID, [], '00:30:02', PuzzleFixture::PUZZLE_500_02);
        $this->database->executeStatement(
            "INSERT INTO result_reaction (id, kind, created_at, solving_time_id, player_id) VALUES (:id, 'applause', " . TestClock::SQL_NOW . ", :time, :friend)",
            ['id' => Uuid::uuid7()->toString(), 'time' => $applaudedCopy, 'friend' => PlayerFixture::PLAYER_REGULAR],
        );
        $pairE = $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:10:00', PuzzleFixture::PUZZLE_1000_02);
        $firstTryCopy = $this->addTime(self::PLAYER_USER_ID, [], '01:10:05', PuzzleFixture::PUZZLE_1000_02);
        $this->database->executeStatement('UPDATE puzzle_solving_time SET first_attempt = true WHERE id = :id', ['id' => $firstTryCopy]);

        // Saved after he asked - he never saw it listed
        $requestId = $this->claim('g:michael');
        $laterCopy = $this->addTime(self::PLAYER_USER_ID, [], '00:40:03', PuzzleFixture::PUZZLE_500_01);
        $this->database->executeStatement('UPDATE puzzle_solving_time SET tracked_at = tracked_at + INTERVAL \'1 minute\' WHERE id = :id', ['id' => $laterCopy]);

        $this->messageBus->dispatch(new AnswerGuestLink($requestId, self::MEMBER, true));

        foreach ([$pairA, $pairB, $pairC, $pairD, $pairE] as $pairTime) {
            self::assertSame([], $this->guestNamesOf($pairTime), 'The guest is Michael now');
        }

        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', $plainCopy), 'His plain copy went');
        self::assertSame('guest_link_partners_result', $this->database->fetchOne('SELECT deleted_via FROM solving_time_graveyard WHERE solving_time_id = :id', ['id' => $plainCopy]));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', $copyWithComment), 'A copy with a comment stays');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', $laterCopy), 'A copy saved after the claim stays');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', $applaudedCopy), 'A copy somebody applauded stays');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', $firstTryCopy), 'A first try the kept result does not say stays');

        self::assertSame(1, $this->database->fetchOne("SELECT COUNT(*) FROM notification WHERE type = 'GuestClaimAccepted' AND player_id = :player AND actor_player_id = :member", ['player' => self::PLAYER, 'member' => self::MEMBER]));
    }

    public function testADeclinedClaimIsNeverAskedAgain(): void
    {
        $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:00:00');
        $requestId = $this->claim('g:michael');
        $this->messageBus->dispatch(new AnswerGuestLink($requestId, self::MEMBER, false));

        $this->claim('g:michael');

        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM guest_link_request WHERE requester_id = :id', self::MEMBER));
        $getGuestClaims = self::getContainer()->get(GetGuestClaims::class);
        self::assertSame([], $getGuestClaims->candidatesFor(self::PLAYER, $getGuestClaims->namesOf(self::PLAYER)));
    }

    public function testAMemberWhoBlocksThePlayerIsNeverAsked(): void
    {
        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::MEMBER, 'blocked' => self::PLAYER],
        );
        $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:00:00');

        $this->claim('g:michael');

        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM guest_link_request WHERE requester_id = :id', self::MEMBER));
    }

    public function testABlockAfterTheQuestionLeavesItUnanswerable(): void
    {
        $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:00:00');
        $requestId = $this->claim('g:michael');
        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::PLAYER, 'blocked' => self::MEMBER],
        );

        $this->expectException(GuestLinkRequestNotFound::class);
        $this->messageBus->dispatch(new AnswerGuestLink($requestId, self::MEMBER, true));
    }

    public function testWhenTheMemberAskedAlreadyThePlayerAnswersThatInsteadOfClaiming(): void
    {
        $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:00:00');
        $this->messageBus->dispatch(new RequestGuestLink(Uuid::uuid7(), self::MEMBER, 'g:michael', '#player3'));

        try {
            $this->claim('g:michael');
            self::fail('Two questions waiting for each other');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(GuestLinkNotPossible::class, $exception->getPrevious());
        }
    }

    public function testSayingYesRemovesEveryOtherOpenQuestionAboutTheGuest(): void
    {
        $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:00:00');
        // The member asked somebody else first; then Michael claims it
        $otherQuestion = Uuid::uuid7();
        $this->messageBus->dispatch(new RequestGuestLink($otherQuestion, self::MEMBER, 'g:michael', '#admin'));
        $requestId = $this->claim('g:michael');

        $this->messageBus->dispatch(new AnswerGuestLink($requestId, self::MEMBER, true));

        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM guest_link_request WHERE id = :id', $otherQuestion->toString()));

        // …and the admin cannot say yes to a guest that is gone
        $this->expectException(GuestLinkRequestNotFound::class);
        $this->messageBus->dispatch(new AnswerGuestLink($otherQuestion->toString(), PlayerFixture::PLAYER_ADMIN, true));
    }

    public function testCandidatesComeFromTheNameAndAreCountedWithTheSolvesSavedToo(): void
    {
        $this->addTime(self::MEMBER_USER_ID, ['Michael'], '01:00:00', PuzzleFixture::PUZZLE_1500_01);
        $this->addTime(self::MEMBER_USER_ID, ['Mike'], '01:20:00', PuzzleFixture::PUZZLE_1000_01);
        $this->addTime(self::PLAYER_USER_ID, [], '01:00:05', PuzzleFixture::PUZZLE_1500_01);

        $getGuestClaims = self::getContainer()->get(GetGuestClaims::class);
        $candidates = $getGuestClaims->candidatesFor(self::PLAYER, $getGuestClaims->namesOf(self::PLAYER));

        // "Michael Johnson" fits the guest "Michael", never "Mike"; Sarah is found by the solve both saved
        self::assertCount(1, $candidates);
        self::assertSame('g:michael', $candidates[0]->guestKey);
        self::assertSame(self::MEMBER, $candidates[0]->partnerId);
        self::assertSame(1, $candidates[0]->savedTooCount);

        // A name the player types finds "Mike" too
        $withTyped = $getGuestClaims->candidatesFor(self::PLAYER, $getGuestClaims->namesOf(self::PLAYER, ['Mike']));
        self::assertEqualsCanonicalizing(['g:michael', 'g:mike'], array_map(static fn ($candidate): string => $candidate->guestKey, $withTyped));
    }

    private function claim(string $guestKey): string
    {
        $requestId = Uuid::uuid7();
        $this->messageBus->dispatch(new ClaimGuestPlace($requestId, self::PLAYER, self::MEMBER, $guestKey));

        return $requestId->toString();
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function addTime(string $userId, array $groupPlayers, string $time, string $puzzleId = PuzzleFixture::PUZZLE_1500_01, null|string $comment = null): string
    {
        $timeId = Uuid::uuid7();

        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: null,
            time: $time,
            comment: $comment,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));

        return $timeId->toString();
    }

    /**
     * @return list<string>
     */
    private function guestNamesOf(string $timeId): array
    {
        /** @var list<string> $names */
        $names = $this->database->fetchFirstColumn(
            "SELECT puzzler ->> 'player_name' FROM puzzle_solving_time, json_array_elements(team -> 'puzzlers') AS puzzler WHERE id = :id AND puzzler ->> 'player_id' IS NULL",
            ['id' => $timeId],
        );

        return $names;
    }

    private function rowCount(string $sql, string $id): int
    {
        $count = $this->database->fetchOne($sql, ['id' => $id]);
        assert(is_int($count));

        return $count;
    }
}
