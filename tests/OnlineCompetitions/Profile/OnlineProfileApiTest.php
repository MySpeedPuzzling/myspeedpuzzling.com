<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\Profile;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The compete page's part B endpoints (docs/features/online-competitions/venue-parts.md §1 "As built: B"):
 * `GET/POST /api/compete/{token}/profile` (the switch, the window's answers - OnlineProfileWindow) and
 * `GET /api/compete/{token}/people/{participantId}/card` (OnlinePeople::cardFor()) - who gets what, one render each.
 */
final class OnlineProfileApiTest extends WebTestCase
{
    public function testTheSwitchIsOfferedToAProvenLinkOnlyAndStoredByAPost(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_participant SET connected_at = COALESCE(connected_at, ' . TestClock::SQL_NOW . '), online_link_confirmed_at = COALESCE(connected_at, ' . TestClock::SQL_NOW . ') WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);

        $answer = self::read($browser, 'GET', OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertTrue($answer['offered']);
        self::assertTrue($answer['on'], 'never answered counts as on (Jan, 2026-12-18)');
        self::assertNull($answer['firstTry'], 'first try is never preselected');

        $answer = self::read($browser, 'POST', OnlineRoundsFixture::TOKEN_CONNECTED, ['on' => false]);
        self::assertFalse($answer['on']);
        self::assertFalse($database->fetchOne('SELECT online_result_to_profile FROM competition_participant WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]));

        $answer = self::read($browser, 'POST', OnlineRoundsFixture::TOKEN_CONNECTED, ['on' => true]);
        self::assertTrue($answer['on']);

        foreach ([[], ['on' => 'yes'], ['firstTry' => 1]] as $body) {
            $browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/profile', content: (string) json_encode($body));
            self::assertResponseStatusCodeSame(422, (string) json_encode($body));
        }

        // A guest's row: the sentence, nothing to store
        $answer = self::read($browser, 'GET', OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertFalse($answer['offered']);
        self::assertNull($answer['on']);
        $browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS . '/profile', content: (string) json_encode(['on' => true]));
        self::assertResponseStatusCodeSame(403);
    }

    public function testACardOpensForAShownPersonWithTheHeartOfWhomTheViewerFollows(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE online_round SET participants_see_each_other = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :viewer OR blocked_id = :viewer', ['viewer' => PlayerFixture::PLAYER_REGULAR]);
        $database->executeStatement("UPDATE player SET favorite_players = json_build_array(:followed::text) WHERE id = :viewer", ['followed' => PlayerFixture::PLAYER_WITH_STRIPE, 'viewer' => PlayerFixture::PLAYER_REGULAR]);
        $database->executeStatement('DELETE FROM player_elo WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $database->insert('player_elo', ['id' => Uuid::uuid7()->toString(), 'player_id' => PlayerFixture::PLAYER_WITH_STRIPE, 'pieces_count' => 500, 'elo_rating' => 0.7416, 'computed_at' => TestClock::FROZEN_NOW]);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);

        $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people');
        self::assertResponseIsSuccessful();
        /** @var array{people: list<array{id: string, following: bool, card: bool}>} $people */
        $people = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $rows = array_column($people['people'], null, 'id');
        self::assertArrayHasKey(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $rows);
        self::assertTrue($rows[OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]['card']);
        self::assertTrue($rows[OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]['following']);

        $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people/' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '/card');
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $card */
        $card = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $card['id']);
        self::assertIsString($card['profileUrl']);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE, $card['profileUrl']);
        self::assertIsArray($card['rating']);
        self::assertSame([500, 742], [$card['rating']['pieces'], $card['rating']['rating']], 'points, as on the MSP Rating page');
        $keys = array_keys($card);
        sort($keys);
        self::assertSame(['avatar', 'country', 'id', 'level', 'name', 'profileUrl', 'rating', 'serverNowMs'], $keys, 'nothing more than the card shows');

        // Nobody with that id, and a guest's row (no account): the same 404
        foreach (['018d0050-0000-0000-0000-000000000999', OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN] as $id) {
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people/' . $id . '/card');
            self::assertResponseStatusCodeSame(404, $id);
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{offered: bool, on: null|bool, result: mixed, firstTry: null|bool, photo: mixed}
     */
    private static function read(KernelBrowser $browser, string $method, string $token, null|array $body = null): array
    {
        $browser->request($method, '/api/compete/' . $token . '/profile', content: $body === null ? null : (string) json_encode($body));
        self::assertResponseIsSuccessful();

        /** @var array{offered: bool, on: null|bool, result: mixed, firstTry: null|bool, photo: mixed} $answer */
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }
}
