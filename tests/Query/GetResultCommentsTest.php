<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Results\ResultSocial\CommentThread;
use SpeedPuzzling\Web\Results\ResultSocial\ResultCommentView;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The thread's rules as queries (docs/features/home-feed/phase-4-comments.md "What a viewer sees of a thread"), for
 * every kind of viewer, through the session like a request (HiddenPlayers and PrivateProfileAccess read the signed-in
 * viewer, never the id argument): rule 2 deleted comments gone, rule 3 an author the viewer blocks left out, rule 4 a
 * comment whose author an owner blocks shown to its author only; a private author not revealed to the viewer masked with
 * no id, name, code or avatar; the count equals what the list shows; summaries' rule 1 for a time that needs verification.
 *
 * The thread of PLAYER_WITH_FAVORITES's public result (fixtures: PLAYER_REGULAR blocks PLAYER_PRIVATE; PLAYER_PRIVATE
 * lets PLAYER_WITH_FAVORITES see her, nobody else):
 * - PUBLIC     by PLAYER_WITH_STRIPE, with REPLY by PLAYER_REGULAR
 * - PRIVATE    by PLAYER_PRIVATE, with REPLY_TO_PRIVATE by PLAYER_WITH_STRIPE
 * - DELETED    by PLAYER_WITH_STRIPE, deleted by its author
 * - SHADOWED   by PLAYER_ADMIN, whom the owner blocks (seeded here)
 */
final class GetResultCommentsTest extends KernelTestCase
{
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;

    private GetResultComments $query;
    private Connection $database;

    /** @var array<string, string> name => comment id */
    private array $ids = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(GetResultComments::class);
        $this->database = self::getContainer()->get(Connection::class);

        $this->database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::OWNER, 'blocked' => PlayerFixture::PLAYER_ADMIN],
        );

        $this->ids['PUBLIC'] = $this->seed(PlayerFixture::PLAYER_WITH_STRIPE, 'Public words', 50);
        $this->ids['REPLY'] = $this->seed(PlayerFixture::PLAYER_REGULAR, 'Reply words', 45, parentId: $this->ids['PUBLIC']);
        $this->ids['PRIVATE'] = $this->seed(PlayerFixture::PLAYER_PRIVATE, 'Private words', 40);
        $this->ids['REPLY_TO_PRIVATE'] = $this->seed(PlayerFixture::PLAYER_WITH_STRIPE, 'Answer to the private words', 35, parentId: $this->ids['PRIVATE']);
        $this->ids['DELETED'] = $this->seed(PlayerFixture::PLAYER_WITH_STRIPE, 'Deleted words', 30, deleted: true);
        $this->ids['SHADOWED'] = $this->seed(PlayerFixture::PLAYER_ADMIN, 'Shadowed words', 20);
    }

    public function testAGuestSeesTheLiveCommentsWithThePrivateAuthorMasked(): void
    {
        TestingViewer::signOut(self::getContainer());
        $thread = $this->query->thread(self::TIME, null);

        self::assertSame(['PUBLIC' => ['REPLY'], 'PRIVATE' => ['REPLY_TO_PRIVATE']], $this->shape($thread));
        self::assertSame(4, $thread->count);

        $private = $this->comment($thread, 'PRIVATE');
        self::assertSame(ResultCommentView::LIVE, $private->state);
        self::assertTrue($private->authorMasked);
        self::assertSame('Private words', $private->content);
        self::assertNull($private->authorId);
        self::assertNull($private->authorName);
        self::assertNull($private->authorCode);
        self::assertNull($private->authorAvatar);
        $this->assertNothingIdentifiesThePrivateAuthor($thread);

        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $this->comment($thread, 'PUBLIC')->authorId);
        $this->assertCountMatches($thread, null, false);
    }

    public function testAReplyToAReplyNamesItsReplyOnlyAsTheViewerSeesIt(): void
    {
        $this->ids['REPLY_BY_PRIVATE'] = $this->seed(PlayerFixture::PLAYER_PRIVATE, 'Private reply', 44, parentId: $this->ids['PUBLIC']);
        $this->ids['REPLY_TO_REPLY'] = $this->seed(PlayerFixture::PLAYER_WITH_STRIPE, 'Answer to the private reply', 43, parentId: $this->ids['PUBLIC'], replyToId: $this->ids['REPLY_BY_PRIVATE']);

        // A guest: the private author is "Hidden Puzzler" there too - no id, name or code through the label
        TestingViewer::signOut(self::getContainer());
        $thread = $this->query->thread(self::TIME, null);
        $replyTo = $this->comment($thread, 'REPLY_TO_REPLY')->replyTo;
        self::assertNotNull($replyTo);
        self::assertSame($this->ids['REPLY_BY_PRIVATE'], $replyTo->id);
        self::assertTrue($replyTo->authorMasked);
        self::assertNull($replyTo->authorDisplayName());
        $this->assertNothingIdentifiesThePrivateAuthor($thread);
        self::assertNull($this->comment($thread, 'REPLY')->replyTo, 'a reply to the top-level comment names nobody');

        // The owner on her allow list sees her name
        TestingViewer::signIn(self::getContainer(), self::OWNER);
        $replyTo = $this->comment($this->query->thread(self::TIME, self::OWNER), 'REPLY_TO_REPLY')->replyTo;
        self::assertNotNull($replyTo);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $replyTo->authorId);

        // Her blocker is not shown her reply - so the label is gone, nothing hints at it
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        $thread = $this->query->thread(self::TIME, PlayerFixture::PLAYER_REGULAR);
        self::assertNull($this->comment($thread, 'REPLY_TO_REPLY')->replyTo);
        $this->assertNothingIdentifiesThePrivateAuthor($thread);
    }

    public function testTheOwnerOnTheAllowListSeesThePrivateAuthorAndNeverTheShadowedComment(): void
    {
        TestingViewer::signIn(self::getContainer(), self::OWNER);
        $thread = $this->query->thread(self::TIME, self::OWNER);

        self::assertSame(['PUBLIC' => ['REPLY'], 'PRIVATE' => ['REPLY_TO_PRIVATE']], $this->shape($thread));
        $private = $this->comment($thread, 'PRIVATE');
        self::assertFalse($private->authorMasked);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $private->authorId);
        $this->assertCountMatches($thread, self::OWNER, false);
    }

    public function testABlockerSeesATombstoneWhereTheBlockedAuthorsCommentWas(): void
    {
        // PLAYER_REGULAR blocks PLAYER_PRIVATE: her comment is a tombstone - its reply by somebody else stays
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        $thread = $this->query->thread(self::TIME, PlayerFixture::PLAYER_REGULAR);

        self::assertSame(['PUBLIC' => ['REPLY'], 'PRIVATE' => ['REPLY_TO_PRIVATE']], $this->shape($thread));
        $tombstone = $this->comment($thread, 'PRIVATE');
        self::assertSame(ResultCommentView::HIDDEN, $tombstone->state);
        self::assertNull($tombstone->content);
        self::assertNull($tombstone->authorId);
        $this->assertNothingIdentifiesThePrivateAuthor($thread);
        self::assertSame(3, $thread->count, 'the tombstone is not counted');
        self::assertTrue($this->comment($thread, 'REPLY')->isOwn);
        $this->assertCountMatches($thread, PlayerFixture::PLAYER_REGULAR, false);
    }

    public function testTheBlockedAuthorStillSeesEverythingAndTheirOwnCommentUnmasked(): void
    {
        // PLAYER_PRIVATE is the blocked side: a block hides one way only - she sees the blocker's reply
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_PRIVATE);
        $thread = $this->query->thread(self::TIME, PlayerFixture::PLAYER_PRIVATE);

        self::assertSame(['PUBLIC' => ['REPLY'], 'PRIVATE' => ['REPLY_TO_PRIVATE']], $this->shape($thread));
        $own = $this->comment($thread, 'PRIVATE');
        self::assertTrue($own->isOwn);
        self::assertFalse($own->authorMasked);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $own->authorId);
        $this->assertCountMatches($thread, PlayerFixture::PLAYER_PRIVATE, false);
    }

    public function testTheShadowedAuthorSeesTheirCommentAndAnAdminSeesNoMore(): void
    {
        // PLAYER_ADMIN is blocked by the owner: their comment is shown to them only, so they cannot tell
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        $thread = $this->query->thread(self::TIME, PlayerFixture::PLAYER_ADMIN);

        self::assertSame(['PUBLIC' => ['REPLY'], 'PRIVATE' => ['REPLY_TO_PRIVATE'], 'SHADOWED' => []], $this->shape($thread));
        self::assertTrue($this->comment($thread, 'SHADOWED')->isOwn);
        self::assertSame(5, $thread->count);
        // An admin is no exception to the masking: not on PLAYER_PRIVATE's allow list
        self::assertTrue($this->comment($thread, 'PRIVATE')->authorMasked);
        $this->assertCountMatches($thread, PlayerFixture::PLAYER_ADMIN, true);

        // ... and nobody else sees it, nor reaches it by id (report, block, a reply's parent)
        self::assertNotNull($this->query->shownTo($this->ids['SHADOWED'], PlayerFixture::PLAYER_ADMIN));
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNull($this->query->shownTo($this->ids['SHADOWED'], PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertNull($this->query->shownTo($this->ids['DELETED'], PlayerFixture::PLAYER_WITH_STRIPE), 'deleted - even for its author');
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        self::assertNull($this->query->shownTo($this->ids['PRIVATE'], PlayerFixture::PLAYER_REGULAR), 'an author the viewer blocks');
        self::assertNotNull($this->query->shownTo($this->ids['PUBLIC'], PlayerFixture::PLAYER_REGULAR));
    }

    public function testATimeThatNeedsVerificationShowsItsThreadToOwnersAndAdminsOnly(): void
    {
        $this->database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => self::TIME]);
        $unknown = Uuid::uuid7()->toString();

        TestingViewer::signOut(self::getContainer());
        $summaries = $this->query->summariesFor([self::TIME, $unknown], null, false);
        self::assertSame([self::TIME], array_keys($summaries), 'an unknown id is left out');
        self::assertFalse($summaries[self::TIME]->threadShown);
        self::assertSame(0, $summaries[self::TIME]->count);

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertFalse($this->query->summariesFor([self::TIME], PlayerFixture::PLAYER_WITH_STRIPE, false)[self::TIME]->threadShown, 'a commenter is no owner');

        TestingViewer::signIn(self::getContainer(), self::OWNER);
        $summary = $this->query->summariesFor([self::TIME], self::OWNER, false)[self::TIME];
        self::assertTrue($summary->threadShown);
        self::assertSame(4, $summary->count);

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        self::assertTrue($this->query->summariesFor([self::TIME], PlayerFixture::PLAYER_ADMIN, true)[self::TIME]->threadShown);
    }

    /**
     * The unread mark ("N new", phase-4-comments.md "Unread mark") per viewer kind: of the comments counted, those by
     * others after the viewer's read mark - only for a participant (an owner, or a commenter, deleted comments too);
     * a commenter without a mark has read up to their own newest comment; never one the viewer isn't shown
     */
    public function testUnreadIsWhatAParticipantIsShownByOthersAfterTheirMark(): void
    {
        // A new comment by PLAYER_PRIVATE - PLAYER_REGULAR blocks her, the owner sees her (allow list)
        $this->seed(PlayerFixture::PLAYER_PRIVATE, 'Newest words', 10);

        // The owner without a mark: everything counted is new (PUBLIC, REPLY, PRIVATE, REPLY_TO_PRIVATE, the newest)
        self::assertSame([5, 5], $this->unread(self::OWNER));

        // ... with a mark: only what came after it
        $this->mark(self::OWNER, 42);
        self::assertSame([5, 3], $this->unread(self::OWNER), 'PRIVATE, REPLY_TO_PRIVATE and the newest');
        $this->mark(self::OWNER, 0);
        self::assertSame([5, 0], $this->unread(self::OWNER), 'read up to now');

        // A commenter without a mark has read up to their own newest comment - their deleted one (30 min ago) too
        self::assertSame([5, 1], $this->unread(PlayerFixture::PLAYER_WITH_STRIPE), 'the newest only');

        // A commenter who blocks its author: neither counted nor new - only REPLY_TO_PRIVATE after their reply
        self::assertSame([3, 1], $this->unread(PlayerFixture::PLAYER_REGULAR));

        // The shadowed commenter: their own comment never new, the newest after it is
        self::assertSame([6, 1], $this->unread(PlayerFixture::PLAYER_ADMIN, true));

        // The newest comment's author: nothing after it
        self::assertSame([5, 0], $this->unread(PlayerFixture::PLAYER_PRIVATE));

        // A mark later than the own comment wins (GREATEST) - and the earlier one never moves it back
        $this->mark(PlayerFixture::PLAYER_WITH_STRIPE, 0);
        self::assertSame([5, 0], $this->unread(PlayerFixture::PLAYER_WITH_STRIPE));

        // A guest: never
        TestingViewer::signOut(self::getContainer());
        $summary = $this->query->summariesFor([self::TIME], null, false)[self::TIME];
        self::assertSame(0, $summary->unread);
        self::assertSame(5, $summary->count);
    }

    public function testNobodyButAParticipantGetsAnUnreadMark(): void
    {
        // PLAYER_WITH_STRIPE's own result: one comment by PLAYER_REGULAR - the owner (PLAYER_WITH_FAVORITES here) of the
        // other thread is no participant of this one
        $time = PuzzleSolvingTimeFixture::TIME_24;
        $this->database->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . " - INTERVAL '5 minutes')",
            ['id' => Uuid::uuid7()->toString(), 'time' => $time, 'player' => PlayerFixture::PLAYER_REGULAR, 'content' => 'Nice one'],
        );
        // Even a read mark of a non-participant (none is ever written for one) makes no unread mark
        $this->database->executeStatement(
            'INSERT INTO result_comment_read (id, player_id, solving_time_id, read_at) VALUES (:id, :player, :time, ' . TestClock::SQL_NOW . " - INTERVAL '1 day')",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::OWNER, 'time' => $time],
        );

        TestingViewer::signIn(self::getContainer(), self::OWNER);
        $summary = $this->query->summariesFor([$time, self::TIME], self::OWNER, false);
        self::assertSame(1, $summary[$time]->count);
        self::assertSame(0, $summary[$time]->unread, 'not an owner, never wrote a comment there');
        self::assertSame(4, $summary[self::TIME]->unread, 'the same statement still answers for the own result');

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame(1, $this->query->summariesFor([$time], PlayerFixture::PLAYER_WITH_STRIPE, false)[$time]->unread, 'the owner');
    }

    public function testYourCommentsListOnlyTheAuthorsOwnRows(): void
    {
        $mine = $this->query->mine(PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertSame(
            [$this->ids['DELETED'], $this->ids['REPLY_TO_PRIVATE'], $this->ids['PUBLIC']],
            array_map(static fn ($comment): string => $comment->id, $mine),
            'newest first, the deleted one kept and marked',
        );
        self::assertNotNull($mine[0]->deletedAt);
        self::assertTrue($mine[1]->isReply);
        foreach ($mine as $comment) {
            self::assertNotSame('Reply words', $comment->content, 'never another player\'s comment');
        }
        self::assertSame([], $this->query->mine(self::OWNER), 'the owner wrote none - comments on their result are not theirs');
        self::assertTrue($this->query->hasAnyOf(PlayerFixture::PLAYER_REGULAR));
        self::assertFalse($this->query->hasAnyOf(self::OWNER));
    }

    /**
     * The thread as top-level name => reply names, in the order shown
     *
     * @return array<string, list<string>>
     */
    private function shape(CommentThread $thread): array
    {
        $names = array_flip($this->ids);
        $shape = [];

        foreach ($thread->comments as $comment) {
            $shape[$names[$comment->id]] = array_map(static fn (ResultCommentView $reply): string => $names[$reply->id], $comment->replies);
        }

        return $shape;
    }

    private function comment(CommentThread $thread, string $name): ResultCommentView
    {
        foreach ($thread->comments as $comment) {
            foreach ([$comment, ...$comment->replies] as $view) {
                if ($view->id === $this->ids[$name]) {
                    return $view;
                }
            }
        }

        self::fail(sprintf('%s is not in the thread', $name));
    }

    // The count equals the list: the live comments and replies shown, never a tombstone - and the summaries agree
    private function assertCountMatches(CommentThread $thread, null|string $viewerId, bool $viewerIsAdmin): void
    {
        $live = 0;

        foreach ($thread->comments as $comment) {
            $live += $comment->state === ResultCommentView::LIVE ? 1 : 0;
            $live += count($comment->replies);
        }

        self::assertSame($live, $thread->count);
        self::assertSame($thread->count, $this->query->summariesFor([self::TIME], $viewerId, $viewerIsAdmin)[self::TIME]->count, 'the summaries count what the thread shows');
    }

    /**
     * [count, unread] of the thread for a signed-in viewer
     *
     * @return array{int, int}
     */
    private function unread(string $viewerId, bool $viewerIsAdmin = false): array
    {
        TestingViewer::signIn(self::getContainer(), $viewerId);
        $summary = $this->query->summariesFor([self::TIME], $viewerId, $viewerIsAdmin)[self::TIME];
        self::assertLessThanOrEqual($summary->count, $summary->unread);

        return [$summary->count, $summary->unread];
    }

    private function mark(string $playerId, int $minutesAgo): void
    {
        $this->database->executeStatement(
            'INSERT INTO result_comment_read (id, player_id, solving_time_id, read_at) VALUES (:id, :player, :time, '
            . TestClock::SQL_NOW . ' - make_interval(mins => CAST(:minutes AS INT))) '
            . 'ON CONFLICT (player_id, solving_time_id) DO UPDATE SET read_at = EXCLUDED.read_at',
            ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'time' => self::TIME, 'minutes' => $minutesAgo],
        );
    }

    private function assertNothingIdentifiesThePrivateAuthor(CommentThread $thread): void
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertIsString($code);
        $dump = print_r($thread, true);

        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $dump);
        self::assertStringNotContainsStringIgnoringCase($code, $dump);
    }

    private function seed(string $authorId, string $text, int $minutesAgo, null|string $parentId = null, bool $deleted = false, null|string $replyToId = null): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, parent_id, reply_to_id, content, created_at, deleted_at, deleted_by) VALUES (:id, :time, :player, :parent, :replyTo, :content, '
            . TestClock::SQL_NOW . ' - make_interval(mins => CAST(:minutes AS INT)), '
            . 'CASE WHEN CAST(:deleted AS BOOLEAN) THEN ' . TestClock::SQL_NOW . " END, CASE WHEN CAST(:deleted AS BOOLEAN) THEN 'author' END)",
            ['id' => $id, 'time' => self::TIME, 'player' => $authorId, 'parent' => $parentId, 'replyTo' => $replyToId, 'content' => $text, 'minutes' => $minutesAgo, 'deleted' => $deleted ? 'true' : 'false'],
        );

        return $id;
    }
}
