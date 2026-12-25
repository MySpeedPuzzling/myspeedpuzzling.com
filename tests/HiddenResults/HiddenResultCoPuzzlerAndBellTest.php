<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * The people around a hidden result through real pages (docs/features/hidden-results.md §15 "What the owner sees"):
 * a registered co-puzzler sees the row read-only in their own block (D2), a tracker they block is left out, a private
 * tracker is "a private player" with nothing that names them; the owner's bell reads both new notifications back.
 */
final class HiddenResultCoPuzzlerAndBellTest extends WebTestCase
{
    use HiddenResultScenario;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testACoPuzzlerSeesTheRowReadOnly(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)]]);

        $block = $this->ownBlockOf(PlayerFixture::PLAYER_WITH_FAVORITES);

        self::assertStringContainsString('data-hidden-result-id="' . $id . '"', $block);
        self::assertStringContainsString('Added by', $block);
        self::assertStringNotContainsString('<form', $block, 'A co-puzzler\'s row has no actions.');
        self::assertStringNotContainsString('/change-time', $block);

        foreach (['show-now', 'delete', 'not-first-try'] as $action) {
            $this->browser->request('POST', '/en/hidden-results/' . $id . '/' . $action, ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
            self::assertResponseStatusCodeSame(404, $action);
        }

        self::assertNotNull($this->hiddenRow($id));
        self::assertNull($this->resultRow($id));
    }

    public function testThePuzzleACompetitionKeepsSecretFromTheCoPuzzlerIsNotNamed(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)]]);
        $name = self::text($this->db()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_1500_02]));
        // The puzzle became a secret (not yet approved) competition puzzle of somebody else meanwhile
        $this->db()->executeStatement('UPDATE puzzle SET hide_until = :later, approved = false, added_by_user_id = :other WHERE id = :id', [
            'other' => PlayerFixture::PLAYER_PRIVATE,
            'later' => $this->clock()->now()->modify('+10 days')->format('Y-m-d H:i:s'),
            'id' => PuzzleFixture::PUZZLE_1500_02,
        ]);

        $block = $this->ownBlockOf(PlayerFixture::PLAYER_WITH_FAVORITES);

        self::assertStringContainsString('data-hidden-result-id="' . $id . '"', $block);
        self::assertStringContainsString('A puzzle kept secret for now', $block);
        self::assertStringNotContainsString($name, $block);
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_1500_02, $block, 'Not even the id: it opens the puzzle once it is known');
        self::assertStringNotContainsString('<img', $block);
    }

    public function testATrackerTheCoPuzzlerBlocksIsLeftOut(): void
    {
        $id = $this->saveHidden(
            playerId: PlayerFixture::PLAYER_WITH_FAVORITES,
            payloadOverrides: ['groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_REGULAR)]],
        );
        $this->db()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
        $html = (string) $this->browser->getResponse()->getContent();

        self::assertStringNotContainsString($id, $html);
        self::assertStringNotContainsString('id="hidden-results"', $html);
    }

    public function testAPrivateTrackerIsAPrivatePlayerAndNothingNamesThem(): void
    {
        $id = $this->saveHidden(
            playerId: PlayerFixture::PLAYER_PRIVATE,
            payloadOverrides: ['groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_ADMIN), '#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)]],
        );
        $tracker = $this->db()->fetchAssociative('SELECT name, code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertIsArray($tracker);
        $name = self::text($tracker['name']);

        $block = $this->ownBlockOf(PlayerFixture::PLAYER_ADMIN);

        self::assertStringContainsString('data-hidden-result-id="' . $id . '"', $block);
        self::assertStringContainsString('a private player', $block);
        self::assertStringNotContainsString($name, $block);
        self::assertStringNotContainsStringIgnoringCase('#' . self::text($tracker['code']), $block);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $block);

        // Somebody on her allow list (PrivateProfileViewerFixture) sees who it is
        $this->browser->getCookieJar()->clear();
        $this->browser->restart();
        self::assertStringContainsString('Added by ' . $name, $this->ownBlockOf(PlayerFixture::PLAYER_WITH_FAVORITES));
    }

    public function testTheBellShowsBothNotificationsOfTheOwner(): void
    {
        // Shown: the release writes HiddenResultShown with the result as its target
        $shown = $this->inDays(1);
        $shownId = $this->saveHidden($shown);
        $this->moveClockTo($shown->releaseAt->modify('+1 second'));
        $this->bus()->dispatch(new ReleaseHiddenResult($shownId));

        // Needs attention: a first try saved the normal way meanwhile refuses the release
        $refused = $this->inDays(1);
        $refusedId = $this->saveHidden($refused, puzzleId: PuzzleFixture::PUZZLE_1000_05, payloadOverrides: ['firstAttempt' => true]);
        $this->bus()->dispatch($this->firstTryOf(PuzzleFixture::PUZZLE_1000_05));
        $this->moveClockTo($refused->releaseAt->modify('+1 second'));
        $this->bus()->dispatch(new ReleaseHiddenResult($refusedId));
        $row = $this->hiddenRow($refusedId);
        self::assertNotNull($row);
        self::assertSame('needs_attention', $row['status']);

        $types = [];

        foreach (self::getContainer()->get(GetNotifications::class)->forPlayer(PlayerFixture::PLAYER_REGULAR, 50) as $notification) {
            $types[] = $notification->notificationType;

            if ($notification->notificationType === NotificationType::HiddenResultShown) {
                self::assertSame(PuzzleFixture::PUZZLE_1500_02, $notification->puzzleId);
            }

            if ($notification->notificationType === NotificationType::HiddenResultNeedsAttention) {
                self::assertSame(PuzzleFixture::PUZZLE_1000_05, $notification->puzzleId);
            }
        }

        self::assertContains(NotificationType::HiddenResultShown, $types);
        self::assertContains(NotificationType::HiddenResultNeedsAttention, $types);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $page = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('is shown now', $page);
        self::assertStringContainsString('have a look', $page);
        self::assertStringContainsString('/en/result/' . $shownId, $page);
        self::assertStringContainsString('#hidden-results', $page);
    }

    public function testARefusalThroughTheDelayedMessageNeedsTheOwnersLook(): void
    {
        $until = $this->inDays(1);
        $id = $this->saveHidden($until, puzzleId: PuzzleFixture::PUZZLE_1000_04, payloadOverrides: ['firstAttempt' => true]);
        $this->bus()->dispatch($this->firstTryOf(PuzzleFixture::PUZZLE_1000_04));
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        // As the async worker gets it: outside a transaction, the release refused inside it
        $this->bus()->dispatch(new Envelope(new ReleaseHiddenResultWhenDue($id, $until->releaseAt), [new ReceivedStamp('async')]));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

        $row = $this->hiddenRow($id);
        self::assertNotNull($row);
        self::assertSame('needs_attention', $row['status']);
        self::assertSame('first_try_taken', $row['failure']);
        self::assertNull($this->resultRow($id));
        self::assertSame(1, $this->rowCount(
            "SELECT COUNT(*) FROM notification WHERE type = 'HiddenResultNeedsAttention' AND target_hidden_result_id = :id",
            ['id' => $id],
        ));
    }

    /**
     * The "Hidden for now" block of the player's own profile, as they see it
     */
    private function ownBlockOf(string $playerId): string
    {
        TestingLogin::asPlayer($this->browser, $playerId);
        $crawler = $this->browser->request('GET', '/en/player-profile/' . $playerId);
        self::assertResponseIsSuccessful();
        $block = $crawler->filter('#hidden-results');
        self::assertCount(1, $block, 'The block is shown to a co-puzzler without rows of their own.');

        return (string) $block->outerHtml();
    }

    private function codeOf(string $playerId): string
    {
        return self::text($this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]));
    }

    /**
     * A first try of the puzzle saved the normal way meanwhile
     */
    private function firstTryOf(string $puzzleId): AddPuzzleSolvingTime
    {
        return new AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: $puzzleId,
            competitionId: null,
            time: '00:50:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: true,
            unboxed: false,
        );
    }
}
