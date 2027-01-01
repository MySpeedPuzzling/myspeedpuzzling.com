<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultComments;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\PruneDeletedResultComments;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ModerationActionType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Comments on results end to end (docs/features/home-feed/phase-4-comments.md "Comments: the rules", "Notifications"):
 * who may comment, replies one level deep, edit window, deletes, the bell rows, and the privacy rules - a blocked
 * author's comment is shown to its author only and notifies nobody, a private author is a Hidden Puzzler.
 */
final class ResultCommentsTest extends WebTestCase
{
    // PLAYER_WITH_FAVORITES's solo time on PUZZLE_1000_01 - public owner, not an admin
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testACommentIsPostedShownAndTheOwnerGetsOneRow(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, 'Beautiful colours!');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Beautiful colours!', (string) $this->browser->getResponse()->getContent());

        $this->comment(self::TIME, 'And a second one');
        self::assertResponseIsSuccessful();

        self::assertSame(2, $this->comments(self::TIME));
        self::assertSame(1, $this->notifications(self::OWNER, 'ResultComments'), 'one row per receiver and result, reopened');
        self::assertSame(1, self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer(self::OWNER) >= 1 ? 1 : 0);

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('#comments-' . self::TIME . ' .rc-text'));
    }

    public function testTheOwnerAnswersOnTheirOwnResultWithoutTellingThemself(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $this->comment(self::TIME, 'Thank you all');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->comments(self::TIME));
        self::assertSame(0, $this->notifications(self::OWNER, 'ResultComments'));
    }

    public function testEmptyAndTooLongAreRefusedWithTheTextKept(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, "  \n\n  ");
        self::assertResponseStatusCodeSame(422);

        $long = str_repeat('a', 1001);
        $this->comment(self::TIME, $long);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($long, (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, $this->comments(self::TIME));
    }

    public function testRepliesStayOneLevelDeepAndTellTheSubThread(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment(self::TIME, 'Top level');
        $top = $this->lastCommentId(PlayerFixture::PLAYER_REGULAR);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->comment(self::TIME, 'A reply', $top);
        self::assertResponseIsSuccessful();
        $reply = $this->lastCommentId(PlayerFixture::PLAYER_ADMIN);
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'));

        // A reply to a reply goes under the same top-level comment and tells both earlier participants
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->comment(self::TIME, 'Another reply', $reply);
        self::assertResponseIsSuccessful();

        self::assertSame($top, self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT parent_id::text FROM result_comment WHERE player_id = :player ORDER BY created_at DESC LIMIT 1',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE],
        ));
        self::assertSame($reply, self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT reply_to_id::text FROM result_comment WHERE player_id = :player ORDER BY created_at DESC LIMIT 1',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE],
        ), 'it remembers the reply it answers');
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_ADMIN, 'ResultCommentReplies'));
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'));

        // "▸ Name" links to the reply it answers; a plain reply to the top-level comment carries none
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        $to = $crawler->filter('#comments-' . self::TIME . ' .rc-to');
        self::assertCount(1, $to);
        self::assertSame('#comment-' . $reply, $to->attr('href'));
        // The owner hears about every comment through their own row, never a reply row
        self::assertSame(1, $this->notifications(self::OWNER, 'ResultComments'));
        self::assertSame(0, $this->notifications(self::OWNER, 'ResultCommentReplies'));
    }

    public function testTheAuthorEditsWithinFifteenMinutesOnly(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment(self::TIME, 'Typo here');
        $id = $this->lastCommentId(PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/en/result-comment/' . $id . '/edit', ['_token' => 'csrf-token', 'text' => 'Fixed'], server: self::streamHeaders());
        self::assertResponseIsSuccessful();
        self::assertSame('Fixed', $this->content($id));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('POST', '/en/result-comment/' . $id . '/edit', ['_token' => 'csrf-token', 'text' => 'Not mine'], server: self::streamHeaders());
        self::assertResponseStatusCodeSame(404);

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE result_comment SET created_at = ' . TestClock::SQL_NOW . " - INTERVAL '20 minutes' WHERE id = :id",
            ['id' => $id],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('POST', '/en/result-comment/' . $id . '/edit', ['_token' => 'csrf-token', 'text' => 'Too late'], server: self::streamHeaders());
        self::assertResponseStatusCodeSame(404);
        self::assertSame('Fixed', $this->content($id));
    }

    public function testDeletesBelongToTheAuthorAndTheOwnersAndAreSoft(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment(self::TIME, 'Delete me later');
        $id = $this->lastCommentId(PlayerFixture::PLAYER_REGULAR);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('POST', '/en/result-comment/' . $id . '/delete', ['_token' => 'csrf-token'], server: self::streamHeaders());
        self::assertResponseStatusCodeSame(404, 'a stranger');

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('POST', '/en/result-comment/' . $id . '/delete', ['_token' => 'csrf-token'], server: self::streamHeaders());
        self::assertResponseIsSuccessful();

        $row = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT deleted_by, content FROM result_comment WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);
        self::assertSame('owner', $row['deleted_by']);
        self::assertSame('Delete me later', $row['content'], 'kept 30 days for moderation');

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringNotContainsString('Delete me later', (string) $this->browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('#comment-' . $id));
    }

    public function testThePruneErasesDeletedTextAfterThirtyDays(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $top = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Old deleted with a reply', deletedDaysAgo: 31);
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_ADMIN, 'A live reply', parentId: $top);
        $alone = $this->seedComment(self::TIME, PlayerFixture::PLAYER_WITH_STRIPE, 'Old deleted alone', deletedDaysAgo: 31);
        $recent = $this->seedComment(self::TIME, PlayerFixture::PLAYER_WITH_STRIPE, 'Recently deleted', deletedDaysAgo: 2);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PruneDeletedResultComments());

        self::assertSame('', $database->fetchOne('SELECT content FROM result_comment WHERE id = :id', ['id' => $top]), 'a tombstone for its reply');
        self::assertFalse($database->fetchOne('SELECT 1 FROM result_comment WHERE id = :id', ['id' => $alone]));
        self::assertSame('Recently deleted', $database->fetchOne('SELECT content FROM result_comment WHERE id = :id', ['id' => $recent]));
    }

    public function testAResultNeedingVerificationTakesNoComments(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => self::TIME]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, 'Wow');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->comments(self::TIME));
    }

    public function testAMutedPlayerIsTold(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET messaging_muted = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, 'Hello');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->comments(self::TIME));
    }

    /**
     * The shadow rule (D-shadow): the owner blocked the author - the author gets the same answer and sees their comment,
     * the owner and everybody else never do, and nobody is told
     */
    public function testABlockedAuthorsCommentIsShownToItsAuthorOnly(): void
    {
        $this->block(self::OWNER, PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, 'Shadowed words');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Shadowed words', (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, $this->notifications(self::OWNER, 'ResultComments'));

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringNotContainsString('Shadowed words', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringNotContainsString('Shadowed words', (string) $this->browser->getResponse()->getContent());
        $this->browser->request('GET', '/en/result-comments/counts?ids=' . self::TIME);
        self::assertStringContainsString('"' . self::TIME . '":0', (string) $this->browser->getResponse()->getContent());
    }

    public function testAPrivateAuthorIsAHiddenPuzzlerWithNoIdOrCode(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $this->comment(self::TIME, 'From a private player');
        self::assertResponseIsSuccessful();

        // Not on her allow list: a Hidden Puzzler
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        $html = (string) $this->browser->getResponse()->getContent();

        self::assertStringContainsString('From a private player', $html);
        self::assertStringContainsString('Hidden Puzzler', $html);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $html);
        self::assertStringNotContainsString('Jane Smith', $html);
        self::assertStringNotContainsStringIgnoringCase('player2', $html);

        // On her allow list (the result's owner): named
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringContainsString('Jane Smith', (string) $this->browser->getResponse()->getContent());

        // PLAYER_REGULAR blocks her (UserBlockFixture): never shown at all
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringNotContainsString('From a private player', (string) $this->browser->getResponse()->getContent());
    }

    public function testAGuestSeesTheCountButNoText(): void
    {
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Only for signed-in eyes');

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#comments-' . self::TIME));
        self::assertStringNotContainsString('Only for signed-in eyes', (string) $this->browser->getResponse()->getContent());
    }

    public function testYourCommentsListsOnlyOwnWords(): void
    {
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Mine to keep');
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_ADMIN, 'Somebody else');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/my-comments');

        self::assertResponseIsSuccessful();
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Mine to keep', $html);
        self::assertStringNotContainsString('Somebody else', $html);
    }

    /**
     * "Show earlier comments" twice (more than two windows of top-level comments): every answer carries the Turbo Frame
     * that asked - the first `rc-earlier-<time>`, the next its nested `rc-earlier-<time>-<first id>`
     */
    public function testShowEarlierAnswersTheFrameThatAskedEveryTime(): void
    {
        for ($i = 0; $i < GetResultComments::WINDOW * 2 + 5; $i++) {
            $this->seedComment(self::TIME, PlayerFixture::PLAYER_ADMIN, 'Comment number ' . $i);
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        $frame = 'rc-earlier-' . self::TIME;
        $link = $crawler->filter('turbo-frame#' . $frame . ' a.rc-earlier');
        self::assertCount(1, $link);
        self::assertSame($frame, $link->attr('data-turbo-frame'));
        self::assertNotNull($link->attr('data-brings-more'), 'after ten seconds it says that it takes long (assets/frame_more.js)');

        $crawler = $this->browser->request('GET', (string) $link->attr('href'), server: ['HTTP_TURBO_FRAME' => $frame]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#' . $frame), 'the first answer has the frame that asked');
        self::assertCount(GetResultComments::WINDOW, $crawler->filter('turbo-frame#' . $frame . ' > ol > li'));

        $next = $crawler->filter('turbo-frame#' . $frame . ' turbo-frame a.rc-earlier');
        self::assertCount(1, $next);
        self::assertNotNull($next->attr('data-brings-more'));
        $nested = (string) $next->attr('data-turbo-frame');
        self::assertStringStartsWith($frame . '-', $nested);

        $crawler = $this->browser->request('GET', (string) $next->attr('href'), server: ['HTTP_TURBO_FRAME' => $nested]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#' . $nested), 'the second answer has the nested frame that asked');
        self::assertCount(5, $crawler->filter('turbo-frame#' . $nested . ' > ol > li'));
        self::assertCount(0, $crawler->filter('a.rc-earlier'), 'nothing earlier is left');

        // A frame id of another result is not an "earlier" frame: the plain thread page
        $this->browser->request('GET', (string) $next->attr('href'), server: ['HTTP_TURBO_FRAME' => 'rc-earlier-' . PuzzleSolvingTimeFixture::TIME_16]);
        self::assertStringNotContainsString('<turbo-frame id="rc-earlier-' . PuzzleSolvingTimeFixture::TIME_16 . '"', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * A refused edit (whitespace only) stays in its edit form - the typed text and the message under the field, never
     * the whole thread morphed back to the stored text; Cancel turns only that frame back into the comment
     */
    public function testARefusedEditStaysInItsFormAndCancelRestoresTheComment(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment(self::TIME, 'Original words');
        $id = $this->lastCommentId(PlayerFixture::PLAYER_REGULAR);

        // Cancel and every other way out ask once the words differ
        $crawler = $this->browser->request('GET', '/en/result-comment/' . $id . '/edit', server: ['HTTP_TURBO_FRAME' => 'rc-body-' . $id]);
        $guard = $crawler->filter('turbo-frame#rc-body-' . $id . ' > [data-controller~="leave-question"]');
        self::assertCount(1, $guard->filter('template[data-leave-question-target="question"]'));
        self::assertCount(1, $guard->filter('form.rc-edit a[href$="?cancel=1"]'));
        self::assertNull($guard->attr('data-leave-question-refused-value'));

        $this->browser->request('POST', '/en/result-comment/' . $id . '/edit', ['_token' => 'csrf-token', 'text' => "   \n  "], server: self::streamHeaders());
        self::assertResponseStatusCodeSame(422);
        $answer = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('data-leave-question-refused-value="true"', $answer);
        self::assertStringContainsString('<turbo-stream action="replace" target="rc-body-' . $id . '">', $answer);
        self::assertStringContainsString('class="rc-error"', $answer);
        self::assertStringNotContainsString('target="comments-', $answer, 'the thread is not re-rendered');
        self::assertSame('Original words', $this->content($id));

        $crawler = $this->browser->request('GET', '/en/result-comment/' . $id . '/edit?cancel=1', server: ['HTTP_TURBO_FRAME' => 'rc-body-' . $id]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#rc-body-' . $id . ' p.rc-text'));
        self::assertStringContainsString('Original words', $crawler->filter('turbo-frame#rc-body-' . $id)->text());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/result-comment/' . $id . '/edit?cancel=1');
        self::assertResponseStatusCodeSame(404, 'only the author');
    }

    /**
     * The result's owner may delete every comment on it - also on a result imported from an event, where
     * isEditableBy() is false: the first render and every stream answer agree (ReactableResult::isOwnedBy())
     */
    public function testTheOwnerOfAnImportedResultGetsDeleteOnEveryComment(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle_solving_time SET created_via = 'event_import' WHERE id = :id",
            ['id' => self::TIME],
        );
        $id = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'On an imported result');

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#comment-' . $id . ' form[action$="/result-comment/' . $id . '/delete"]'));
    }

    /**
     * D-private-results: a private player's result takes comments from the people who may open it (the allow list)
     * and is a 404 for everybody else
     */
    public function testAPrivateTrackersResultTakesCommentsFromTheAllowListOnly(): void
    {
        // PLAYER_PRIVATE's solo result; PLAYER_WITH_FAVORITES is on her allow list (PrivateProfileViewerFixture)
        $time = PuzzleSolvingTimeFixture::TIME_16;

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->comment($time, 'A stranger');
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->comment($time, 'From the allow list');
        self::assertResponseIsSuccessful();

        self::assertSame(1, $this->comments($time));
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_PRIVATE, 'ResultComments'));
    }

    /**
     * Report a comment (content-reports.md, type result_comment): another player's comment shown to the reporter is
     * reported with its author as the subject; the reporter's own, an unknown or a shadowed one is a 404
     */
    public function testACommentIsReportedWithItsAuthorAndOnlyWhenShown(): void
    {
        $id = $this->seedComment(self::TIME, PlayerFixture::PLAYER_ADMIN, 'Rude words');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/report/result_comment/' . $id, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[data-testid="content-report-form"]')->form();
        $this->browser->submit($form, ['content_report_form[reason]' => 'harassment'], ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertLessThan(400, $this->browser->getResponse()->getStatusCode());

        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            "SELECT reported_player_id::text AS reported, reporter_id::text AS reporter, content_snapshot FROM content_report WHERE subject_type = 'result_comment' AND subject_id = :id",
            ['id' => $id],
        );
        self::assertIsArray($row);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $row['reported']);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $row['reporter']);
        self::assertIsString($row['content_snapshot']);
        self::assertStringContainsString('Rude words', $row['content_snapshot']);

        // Own comment
        $own = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Mine');
        $this->browser->request('GET', '/en/report/result_comment/' . $own);
        self::assertResponseStatusCodeSame(404);

        // Unknown id
        $this->browser->request('GET', '/en/report/result_comment/' . Uuid::uuid7()->toString());
        self::assertResponseStatusCodeSame(404);

        // Shadowed: the owner blocks its author - shown to its author only, so nobody else can report it
        $this->block(self::OWNER, PlayerFixture::PLAYER_WITH_STRIPE);
        $shadowed = $this->seedComment(self::TIME, PlayerFixture::PLAYER_WITH_STRIPE, 'Shadowed');
        $this->browser->request('GET', '/en/report/result_comment/' . $shadowed);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * "Block this player" from a comment (block_by_content, type result_comment) blocks its author - also a private
     * author masked as Hidden Puzzler; never oneself
     */
    public function testBlockingFromACommentBlocksItsAuthorEvenWhenMasked(): void
    {
        // PLAYER_PRIVATE's comment: PLAYER_WITH_STRIPE is not on her allow list - a Hidden Puzzler for them
        $masked = $this->seedComment(self::TIME, PlayerFixture::PLAYER_PRIVATE, 'From a hidden author');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        $form = $crawler->filter('#comment-' . $masked . ' form[action$="/block/result_comment/' . $masked . '"]');
        self::assertCount(1, $form, 'Block in the masked comment\'s menu');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, (string) $crawler->filter('#comment-' . $masked)->outerHtml());
        $csrf = (string) $form->filter('input[name="_token"]')->attr('value');

        $this->browser->request('POST', '/en/block/result_comment/' . $masked, ['_token' => $csrf, 'return' => '/en/result/' . self::TIME]);
        self::assertResponseRedirects('/en/result/' . self::TIME);
        self::assertSame(1, self::int(self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM user_block WHERE blocker_id = :blocker AND blocked_id = :blocked',
            ['blocker' => PlayerFixture::PLAYER_WITH_STRIPE, 'blocked' => PlayerFixture::PLAYER_PRIVATE],
        )));

        $own = $this->seedComment(self::TIME, PlayerFixture::PLAYER_WITH_STRIPE, 'Mine');
        $this->browser->request('POST', '/en/block/result_comment/' . $own, ['_token' => $csrf]);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * An admin removes a comment (`admin_remove_result_comment`): soft-deleted by the moderators, logged as a moderation
     * action; anybody else is refused
     */
    public function testAnAdminRemovesACommentAndOthersCannot(): void
    {
        $id = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Against the rules');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('POST', '/admin/result-comment/' . $id . '/remove', ['_token' => 'csrf-token'], server: self::streamHeaders());
        self::assertGreaterThanOrEqual(400, $this->browser->getResponse()->getStatusCode());
        self::assertSame('Against the rules', $this->content($id));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('POST', '/admin/result-comment/' . $id . '/remove', ['_token' => 'csrf-token'], server: self::streamHeaders());
        self::assertResponseIsSuccessful();

        $database = self::getContainer()->get(Connection::class);
        self::assertSame('moderator', $database->fetchOne('SELECT deleted_by FROM result_comment WHERE id = :id', ['id' => $id]));
        self::assertSame(1, self::int($database->fetchOne(
            'SELECT COUNT(*) FROM moderation_action WHERE action_type = :type AND target_player_id = :player',
            ['type' => ModerationActionType::ResultCommentRemoved->value, 'player' => PlayerFixture::PLAYER_REGULAR],
        )));
    }

    private function comment(string $timeId, string $text, null|string $parentId = null): void
    {
        $this->browser->request('POST', '/en/result/' . $timeId . '/comments', [
            '_token' => 'csrf-token',
            'text' => $text,
            'parent' => $parentId ?? '',
        ], server: self::streamHeaders());
    }

    /**
     * @return array<string, string>
     */
    private static function streamHeaders(): array
    {
        return ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost'];
    }

    private function seedComment(string $timeId, string $playerId, string $text, null|int $deletedDaysAgo = null, null|string $parentId = null): string
    {
        $id = Uuid::uuid7()->toString();
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, parent_id, content, created_at, deleted_at, deleted_by) VALUES (:id, :time, :player, :parent, :content, '
            . TestClock::SQL_NOW . " - INTERVAL '40 days', CASE WHEN CAST(:deleted AS INT) IS NULL THEN NULL ELSE " . TestClock::SQL_NOW . " - make_interval(days => CAST(:deleted AS INT)) END, CASE WHEN CAST(:deleted AS INT) IS NULL THEN NULL ELSE 'author' END)",
            ['id' => $id, 'time' => $timeId, 'player' => $playerId, 'parent' => $parentId, 'content' => $text, 'deleted' => $deletedDaysAgo],
        );

        return $id;
    }

    private function lastCommentId(string $playerId): string
    {
        $id = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT id::text FROM result_comment WHERE player_id = :player ORDER BY created_at DESC, id DESC LIMIT 1',
            ['player' => $playerId],
        );
        self::assertIsString($id);

        return $id;
    }

    private function content(string $commentId): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT content FROM result_comment WHERE id = :id', ['id' => $commentId]);
    }

    private function comments(string $timeId): int
    {
        return self::int(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM result_comment WHERE solving_time_id = :time', ['time' => $timeId]));
    }

    private function notifications(string $playerId, string $type): int
    {
        return self::int(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM notification WHERE player_id = :player AND type = :type', ['player' => $playerId, 'type' => $type]));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function block(string $blocker, string $blocked): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
    }
}
