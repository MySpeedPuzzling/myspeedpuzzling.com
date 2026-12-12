<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/v1/me/hidden-results keeps the read rules of the website's "Hidden for now" block (docs/features/hidden-results.md
 * §16, the guarantees of .claude/rules/queries.md): a tracker the token owner blocks is left out, a private tracker is
 * unnamed (no name, code or id) unless the owner is on the allow list, a puzzle a competition keeps secret from the
 * owner has no id, name, brand or pieces. Nobody else's waiting result is ever listed.
 */
final class HiddenResultApiPrivacyTest extends WebTestCase
{
    use HiddenResultScenario;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testATrackerTheTokenOwnerBlocksIsLeftOut(): void
    {
        $id = $this->saveHidden(
            playerId: PlayerFixture::PLAYER_WITH_FAVORITES,
            payloadOverrides: ['groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_REGULAR)]],
        );
        self::assertStringContainsString($id, $this->listOf(PlayerFixture::PLAYER_REGULAR), 'No canary: the co-puzzler does not see the row.');

        $this->db()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );

        self::assertStringNotContainsString($id, $this->listOf(PlayerFixture::PLAYER_REGULAR));
    }

    public function testAPrivateTrackerIsUnnamed(): void
    {
        $id = $this->saveHidden(
            playerId: PlayerFixture::PLAYER_PRIVATE,
            payloadOverrides: ['groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_ADMIN), '#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)]],
        );
        $tracker = $this->db()->fetchAssociative('SELECT name, code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertIsArray($tracker);
        $name = self::text($tracker['name']);

        $content = $this->listOf(PlayerFixture::PLAYER_ADMIN);
        $row = $this->rowOf($content, $id);
        self::assertFalse($row['is_owner']);
        self::assertNull($row['tracker_name']);
        self::assertStringNotContainsString($name, $content);
        self::assertStringNotContainsStringIgnoringCase('"' . self::text($tracker['code']) . '"', $content);
        self::assertStringNotContainsStringIgnoringCase('#' . self::text($tracker['code']), $content);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $content);

        // Somebody on her allow list (PrivateProfileViewerFixture) sees who it is
        self::assertSame($name, $this->rowOf($this->listOf(PlayerFixture::PLAYER_WITH_FAVORITES), $id)['tracker_name']);
    }

    public function testAPuzzleACompetitionKeepsSecretHasNoNameIdOrBrand(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)]]);
        $name = self::text($this->db()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_1500_02]));
        self::assertStringContainsString($name, $this->listOf(PlayerFixture::PLAYER_WITH_FAVORITES), 'No canary: the puzzle is not named.');

        // The puzzle became a secret (not yet approved) competition puzzle of somebody else meanwhile
        $this->db()->executeStatement('UPDATE puzzle SET hide_until = :later, approved = false, added_by_user_id = :other WHERE id = :id', [
            'other' => PlayerFixture::PLAYER_PRIVATE,
            'later' => $this->clock()->now()->modify('+10 days')->format('Y-m-d H:i:s'),
            'id' => PuzzleFixture::PUZZLE_1500_02,
        ]);

        $content = $this->listOf(PlayerFixture::PLAYER_WITH_FAVORITES);
        $row = $this->rowOf($content, $id);
        self::assertTrue($row['secret_puzzle']);
        self::assertNull($row['puzzle_id']);
        self::assertNull($row['puzzle_name']);
        self::assertNull($row['manufacturer_name']);
        self::assertNull($row['pieces_count']);
        self::assertStringNotContainsString($name, $content);
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_1500_02, $content);
    }

    public function testNobodyElseSeesAWaitingResult(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['groupPlayers' => ['A guest']]);

        foreach ([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES] as $other) {
            self::assertStringNotContainsString($id, $this->listOf($other), $other);
        }

        self::assertStringContainsString($id, $this->listOf(PlayerFixture::PLAYER_REGULAR));
    }

    private function listOf(string $playerId): string
    {
        $this->browser->restart();
        PatTestHelper::addBearerToken($this->browser, PatTestHelper::createToken($this->browser, $playerId));
        $this->browser->request('GET', '/api/v1/me/hidden-results');
        self::assertResponseIsSuccessful();

        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function rowOf(string $content, string $id): array
    {
        $list = json_decode($content, true);
        self::assertIsArray($list);
        self::assertIsArray($list['hidden_results']);

        foreach ($list['hidden_results'] as $row) {
            self::assertIsArray($row);

            if (($row['id'] ?? null) === $id) {
                /** @var array<string, mixed> $row */
                return $row;
            }
        }

        self::fail('The row is not listed.');
    }

    private function codeOf(string $playerId): string
    {
        return self::text($this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]));
    }
}
