<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleQa;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerPuzzleQuestion;
use SpeedPuzzling\Web\Message\DeletePuzzleQaEntry;
use SpeedPuzzling\Web\Message\MarkPuzzleQaHelpful;
use SpeedPuzzling\Web\Message\RemovePuzzleQaEntryByModerators;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The bell rows of puzzle Q&A on their own (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications"): who gets
 * which type (asked = each routed player, answered = the asker only, helpful = the answer's author and only for the
 * asker's mark), never across a block either way nor for a shadowed answer, the asker named in "asked" only when public
 * by their OWN setting, the newest answer with its own author, the "Answers to my questions" switch and the flag per
 * receiver - and when a written row leaves the bell: deleted or removed entries, a block since, a secret puzzle, the flag
 * off. A row that leaves is gone from the list, the unread count and the push worker's read alike.
 *
 * PUZZLE_1000_02; fixtures: PLAYER_REGULAR blocks PLAYER_PRIVATE, PLAYER_PRIVATE lets PLAYER_WITH_FAVORITES see her.
 */
final class PuzzleQaNotificationsTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAskedRowsAreOnePerReceiverAndNameTheAskerOnlyByTheirOwnSetting(): void
    {
        $public = $this->seedQuestion(PlayerFixture::PLAYER_ADMIN, 'Where do I start?');
        $private = $this->seedQuestion(PlayerFixture::PLAYER_PRIVATE, 'Private asks?');

        // The routing hands the same receivers twice (a retried wave): still one row each
        $this->asked($public, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR);
        $this->asked($public, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR);
        $this->asked($private, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);

        self::assertSame(1, $this->stored(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAsked));
        self::assertSame(2, $this->stored(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAsked));
        self::assertSame(0, $this->stored(PlayerFixture::PLAYER_ADMIN, NotificationType::PuzzleQuestionAsked), 'never the asker');

        $row = $this->shown(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAsked, $public);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $row->commentNamedPlayerId);
        self::assertSame('Where do I start?', $row->commentText);
        self::assertTrue($row->qaNeedsHelp);
        self::assertSame($public, $row->qaQuestionId);

        // A private asker is never named in "asked" (the push reveals nobody) - not even to her allow list
        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES] as $receiver) {
            $masked = $this->shown($receiver, NotificationType::PuzzleQuestionAsked, $private);
            self::assertNull($masked->commentNamedPlayerId, $receiver);
            self::assertNull($masked->commentNamedPlayerName, $receiver);
            self::assertNull($masked->commentNamedPlayerCode, $receiver);
            self::assertSame('Private asks?', $masked->commentText);
        }
    }

    public function testTheAskersAnsweredRowIsReopenedByEveryAnswerWithTheNewestAnswerAndItsOwnAuthor(): void
    {
        $question = $this->seedQuestion(PlayerFixture::PLAYER_REGULAR, 'Sky first?');

        $this->answer(PlayerFixture::PLAYER_WITH_STRIPE, $question, 'Yes, sky first.');
        $row = $this->shown(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAnswered, $question);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $row->commentNamedPlayerId);
        self::assertSame('Yes, sky first.', $row->commentText);
        self::assertSame(1, $row->commentCount);

        $this->database()->executeStatement('UPDATE notification SET read_at = ' . TestClock::SQL_NOW . ' WHERE player_id = :p', ['p' => PlayerFixture::PLAYER_REGULAR]);
        // The next answer is another request: nothing of this one's unit of work is held
        $this->entityManager()->clear();
        self::assertSame(0, $this->unread(PlayerFixture::PLAYER_REGULAR));

        $this->answer(PlayerFixture::PLAYER_ADMIN, $question, 'Border first, then sky.');
        self::assertSame(1, $this->stored(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAnswered), 'one row per question, reopened');
        self::assertSame(1, $this->unread(PlayerFixture::PLAYER_REGULAR));
        $row = $this->shown(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAnswered, $question);
        self::assertNull($row->readAt);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $row->commentNamedPlayerId);
        self::assertSame('Border first, then sky.', $row->commentText);
        self::assertSame(2, $row->commentCount);

        // An earlier answerer is never told about later answers
        self::assertSame(0, $this->stored(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAnswered));
        self::assertSame(0, $this->stored(PlayerFixture::PLAYER_ADMIN, NotificationType::PuzzleQuestionAnswered));
    }

    public function testAPrivateAnswerersWordsComeWithTheAnonymousFormUnlessTheAskerMaySeeHer(): void
    {
        $stranger = $this->seedQuestion(PlayerFixture::PLAYER_WITH_STRIPE, 'Stranger asks?');
        $allowed = $this->seedQuestion(PlayerFixture::PLAYER_WITH_FAVORITES, 'Allowed asks?');

        $this->answer(PlayerFixture::PLAYER_PRIVATE, $stranger, 'Her words to a stranger');
        $this->answer(PlayerFixture::PLAYER_PRIVATE, $allowed, 'Her words to a friend');

        $masked = $this->shown(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAnswered, $stranger);
        self::assertNull($masked->commentNamedPlayerId);
        self::assertNull($masked->commentNamedPlayerName);
        self::assertSame('Her words to a stranger', $masked->commentText);

        $named = $this->shown(PlayerFixture::PLAYER_WITH_FAVORITES, NotificationType::PuzzleQuestionAnswered, $allowed);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $named->commentNamedPlayerId);
    }

    public function testNobodyIsToldAcrossABlockEitherWayNorAboutAShadowedAnswer(): void
    {
        // The asker blocks the answer's author (fixtures): a shadowed answer notifies nobody
        $shadowed = $this->seedQuestion(PlayerFixture::PLAYER_REGULAR, 'Shadowed?');
        $this->answered($shadowed, $this->seedAnswer($shadowed, PlayerFixture::PLAYER_PRIVATE, 'Shadowed answer'));
        self::assertSame(0, $this->stored(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAnswered));

        // The answer's author blocks the asker: nobody is told either (the blocked side must not be able to tell)
        $this->block(PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE);
        $otherWay = $this->seedQuestion(PlayerFixture::PLAYER_WITH_STRIPE, 'Other way?');
        $answer = $this->seedAnswer($otherWay, PlayerFixture::PLAYER_WITH_FAVORITES, 'Answer across a block');
        $this->answered($otherWay, $answer);
        self::assertSame(0, $this->stored(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAnswered));

        // ... and the asker's "This helped" on it thanks nobody
        $this->notifications()->markedHelpful($this->entries()->get($answer), PlayerFixture::PLAYER_WITH_STRIPE);
        $this->entityManager()->flush();
        self::assertSame(0, $this->stored(PlayerFixture::PLAYER_WITH_FAVORITES, NotificationType::PuzzleAnswerHelpful));
    }

    public function testABlockAfterTheRowTakesItAwayBothWays(): void
    {
        $question = $this->seedQuestion(PlayerFixture::PLAYER_WITH_STRIPE, 'Blocked later?');
        $this->asked($question, PlayerFixture::PLAYER_ADMIN);
        $this->answer(PlayerFixture::PLAYER_ADMIN, $question, 'An answer before the block');
        $this->shown(PlayerFixture::PLAYER_ADMIN, NotificationType::PuzzleQuestionAsked, $question);
        $this->shown(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAnswered, $question);

        // The asker blocks the answerer: the asker's "answered" row (its only answer is the blocked player's) and the
        // routed player's "asked" row (a question by somebody who blocks them) both leave
        $this->block(PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN);

        $this->assertGone(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAnswered, $question);
        $this->assertGone(PlayerFixture::PLAYER_ADMIN, NotificationType::PuzzleQuestionAsked, $question);
    }

    public function testTheAnswersSwitchKeepsTheAskerQuiet(): void
    {
        $settings = self::getContainer()->get(FeedSettingsRepository::class)->forPlayer(self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR));
        $settings->changeNotifyQuestionAnswers(false, TestClock::now());
        $this->entityManager()->flush();

        $question = $this->seedQuestion(PlayerFixture::PLAYER_REGULAR, 'Quiet please?');
        $this->answer(PlayerFixture::PLAYER_WITH_STRIPE, $question, 'A quiet answer');

        self::assertSame(0, $this->stored(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAnswered));
    }

    public function testWhileDarkOnlyAdminsGetRowsAndRowsWrittenBeforeLeaveTheOthersBell(): void
    {
        // Written while on, read while off
        $question = $this->seedQuestion(PlayerFixture::PLAYER_REGULAR, 'Before the switch-off?');
        $this->asked($question, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN);
        $this->answer(PlayerFixture::PLAYER_WITH_STRIPE, $question, 'Answer before the switch-off');
        $this->shown(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAnswered, $question);
        $this->shown(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAsked, $question);

        $this->reboot(false);

        $this->assertGone(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAnswered, $question);
        $this->assertGone(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAsked, $question);
        // An admin keeps theirs
        $this->shown(PlayerFixture::PLAYER_ADMIN, NotificationType::PuzzleQuestionAsked, $question);

        // While dark nothing new is written for a player, an admin asker still gets theirs
        $dark = $this->seedQuestion(PlayerFixture::PLAYER_WITH_STRIPE, 'Dark question?');
        $this->answered($dark, $this->seedAnswer($dark, PlayerFixture::PLAYER_ADMIN, 'Admin answers while dark'));
        $adminsQuestion = $this->seedQuestion(PlayerFixture::PLAYER_ADMIN, 'The admin asks while dark?');
        $this->answered($adminsQuestion, $this->seedAnswer($adminsQuestion, PlayerFixture::PLAYER_WITH_STRIPE, 'A player answers the admin'));

        self::assertSame(0, $this->stored(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAnswered));
        self::assertSame(1, $this->stored(PlayerFixture::PLAYER_ADMIN, NotificationType::PuzzleQuestionAnswered));
    }

    public function testHelpfulGoesToTheAnswersAuthorOnlyForTheAskersMarkAndOnlyOnce(): void
    {
        $question = $this->seedQuestion(PlayerFixture::PLAYER_ADMIN, 'Helpful?');
        $answer = $this->answer(PlayerFixture::PLAYER_WITH_STRIPE, $question, 'The answer that helped');

        // Somebody else's Helpful mark notifies nobody
        $this->bus()->dispatch(new MarkPuzzleQaHelpful($answer, PlayerFixture::PLAYER_REGULAR, true));
        self::assertSame(0, $this->stored(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleAnswerHelpful));

        // The asker's mark thanks the author, once per answer ever
        $this->bus()->dispatch(new MarkPuzzleQaHelpful($answer, PlayerFixture::PLAYER_ADMIN, true));
        $this->bus()->dispatch(new MarkPuzzleQaHelpful($answer, PlayerFixture::PLAYER_ADMIN, false));
        $this->bus()->dispatch(new MarkPuzzleQaHelpful($answer, PlayerFixture::PLAYER_ADMIN, true));
        self::assertSame(1, $this->stored(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleAnswerHelpful));

        $row = $this->shown(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleAnswerHelpful, $question);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $row->commentNamedPlayerId);
        self::assertSame('The answer that helped', $row->commentText);
        self::assertSame($answer, $row->qaEntryId);

        // Once the asker marked an answer, the routed players' "asked" row says it has answers
        $this->asked($question, PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($this->shown(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAsked, $question)->qaNeedsHelp);
    }

    public function testDeletedAndRemovedEntriesTakeTheirRowsAway(): void
    {
        $question = $this->seedQuestion(PlayerFixture::PLAYER_ADMIN, 'Deleted later?');
        $answer = $this->answer(PlayerFixture::PLAYER_WITH_STRIPE, $question, 'Deleted answer');
        $this->bus()->dispatch(new MarkPuzzleQaHelpful($answer, PlayerFixture::PLAYER_ADMIN, true));
        $this->shown(PlayerFixture::PLAYER_ADMIN, NotificationType::PuzzleQuestionAnswered, $question);
        $this->shown(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleAnswerHelpful, $question);

        // Its author deletes the only answer: the asker's "answered" row and the author's "helpful" row leave
        $this->bus()->dispatch(new DeletePuzzleQaEntry($answer, PlayerFixture::PLAYER_WITH_STRIPE));
        $this->assertGone(PlayerFixture::PLAYER_ADMIN, NotificationType::PuzzleQuestionAnswered, $question);
        $this->assertGone(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleAnswerHelpful, $question);

        // An admin removes a question: the routed player's "asked" row leaves
        $removed = $this->seedQuestion(PlayerFixture::PLAYER_WITH_FAVORITES, 'Removed by the admins?');
        $this->asked($removed, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->shown(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAsked, $removed);
        $this->bus()->dispatch(new RemovePuzzleQaEntryByModerators($removed, PlayerFixture::PLAYER_ADMIN));
        $this->assertGone(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleQuestionAsked, $removed);
    }

    public function testASecretPuzzleTakesEveryRowAway(): void
    {
        $question = $this->seedQuestion(PlayerFixture::PLAYER_ADMIN, 'Secret later?');
        $this->asked($question, PlayerFixture::PLAYER_REGULAR);
        $answer = $this->answer(PlayerFixture::PLAYER_WITH_STRIPE, $question, 'Answer before the secret');
        $this->bus()->dispatch(new MarkPuzzleQaHelpful($answer, PlayerFixture::PLAYER_ADMIN, true));
        $rows = [
            PlayerFixture::PLAYER_REGULAR => $this->shown(PlayerFixture::PLAYER_REGULAR, NotificationType::PuzzleQuestionAsked, $question),
            PlayerFixture::PLAYER_ADMIN => $this->shown(PlayerFixture::PLAYER_ADMIN, NotificationType::PuzzleQuestionAnswered, $question),
            PlayerFixture::PLAYER_WITH_STRIPE => $this->shown(PlayerFixture::PLAYER_WITH_STRIPE, NotificationType::PuzzleAnswerHelpful, $question),
        ];

        $this->makeSecret();

        foreach ($rows as $reader => $row) {
            $this->assertGone($reader, $row->notificationType ?? throw new \LogicException(), $question);
        }
    }

    /**
     * The row of the type about the question, shown to the reader - in the list, counted unread or read, and read by the
     * push worker alike
     */
    private function shown(string $readerId, NotificationType $type, string $questionId): PlayerNotification
    {
        TestingViewer::signIn(self::getContainer(), $readerId);
        $rows = array_values(array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer($readerId, 50),
            static fn (PlayerNotification $row): bool => $row->notificationType === $type && $row->qaQuestionId === $questionId,
        ));
        self::assertCount(1, $rows, "{$readerId} has no {$type->value} row about the question");
        self::assertNotNull(self::getContainer()->get(GetNotifications::class)->oneForPlayer($readerId, $this->idOf($readerId, $type, $questionId)));

        return $rows[0];
    }

    private function assertGone(string $readerId, NotificationType $type, string $questionId): void
    {
        $notificationId = $this->idOf($readerId, $type, $questionId);
        TestingViewer::signIn(self::getContainer(), $readerId);
        $notifications = self::getContainer()->get(GetNotifications::class);
        $unreadBefore = self::asInt($this->database()->fetchOne('SELECT COUNT(*) FROM notification WHERE id = :id AND read_at IS NULL', ['id' => $notificationId]));

        self::assertSame([], array_values(array_filter(
            $notifications->forPlayer($readerId, 200),
            static fn (PlayerNotification $row): bool => $row->notificationType === $type && $row->qaQuestionId === $questionId,
        )), 'still in the list');
        self::assertNull($notifications->oneForPlayer($readerId, $notificationId), 'the push worker still reads it');
        // The badge counts what the list shows: the stored unread row is not counted
        self::assertSame(1, $unreadBefore, 'the row is stored and unread - no canary');
        self::assertSame($this->unreadShown($readerId), $notifications->countUnreadForPlayer($readerId), 'the badge counts a row the list leaves out');
    }

    /**
     * The stored row of the type about the question (asked and answered target the question, helpful the answer)
     */
    private function idOf(string $readerId, NotificationType $type, string $questionId): string
    {
        $id = $this->database()->fetchOne(
            'SELECT n.id::text FROM notification n INNER JOIN puzzle_qa_entry e ON e.id = n.target_puzzle_qa_entry_id WHERE n.player_id = :p AND n.type = :t AND COALESCE(e.question_id, e.id) = :q',
            ['p' => $readerId, 't' => $type->value, 'q' => $questionId],
        );
        self::assertIsString($id, "{$readerId} has no stored {$type->value} row about the question");

        return $id;
    }

    private function unreadShown(string $readerId): int
    {
        return count(array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer($readerId, 200),
            static fn (PlayerNotification $row): bool => $row->readAt === null,
        ));
    }

    private function unread(string $readerId): int
    {
        TestingViewer::signIn(self::getContainer(), $readerId);

        return self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer($readerId);
    }

    private function stored(string $playerId, NotificationType $type): int
    {
        return self::asInt($this->database()->fetchOne('SELECT COUNT(*) FROM notification WHERE player_id = :p AND type = :t', ['p' => $playerId, 't' => $type->value]));
    }

    private function asked(string $questionId, string ...$receiverIds): void
    {
        $this->notifications()->asked($this->entries()->get($questionId), array_values($receiverIds));
        $this->entityManager()->flush();
    }

    private function answered(string $questionId, string $answerId): void
    {
        $this->notifications()->answered($this->entries()->get($questionId), $this->entries()->get($answerId));
        $this->entityManager()->flush();
    }

    private function answer(string $playerId, string $questionId, string $text): string
    {
        $id = Uuid::uuid7()->toString();
        $this->bus()->dispatch(new AnswerPuzzleQuestion($id, $playerId, $questionId, $text));

        return $id;
    }

    private function seedQuestion(string $askerId, string $text): string
    {
        $id = $this->database()->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), 'question', :puzzle, :player, 'en', :text, "
            . TestClock::SQL_NOW . " - INTERVAL '1 hour', " . TestClock::SQL_NOW . ') RETURNING id::text',
            ['puzzle' => self::PUZZLE, 'player' => $askerId, 'text' => $text],
        );
        self::assertIsString($id);

        return $id;
    }

    private function seedAnswer(string $questionId, string $authorId, string $text): string
    {
        $id = $this->database()->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), 'answer', :puzzle, :player, :question, 'en', :text, " . TestClock::SQL_NOW . ') RETURNING id::text',
            ['puzzle' => self::PUZZLE, 'player' => $authorId, 'question' => $questionId, 'text' => $text],
        );
        self::assertIsString($id);

        return $id;
    }

    private function block(string $blockerId, string $blockedId): void
    {
        $this->database()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blockerId, 'blocked' => $blockedId],
        );
    }

    private function makeSecret(): void
    {
        // Secret: hide_until ahead and a round that hides it everywhere (PuzzleQaGateTest's shape)
        $this->database()->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '5 days' WHERE id = :id", ['id' => self::PUZZLE]);
        $this->database()->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, false, true, 'manual', true)",
            ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_CZECH_FINAL, 'puzzle' => self::PUZZLE],
        );
    }

    /**
     * FEED_QA is read when the services are built: a new kernel for the other value (the data stays - one connection)
     */
    private function reboot(bool $on): void
    {
        self::ensureKernelShutdown();
        $this->overrideFeatureFlagEnv('FEED_QA', $on);
        self::bootKernel();
    }

    private function notifications(): PuzzleQaNotifications
    {
        return self::getContainer()->get(PuzzleQaNotifications::class);
    }

    private function entries(): PuzzleQaEntryRepository
    {
        return self::getContainer()->get(PuzzleQaEntryRepository::class);
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private static function asInt(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }
}
