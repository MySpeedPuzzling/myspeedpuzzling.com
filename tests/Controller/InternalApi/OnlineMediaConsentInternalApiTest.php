<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * docs/features/internal-api.md "Online-competition photos: withdrawn consent": read what is stored of an entry or a
 * player's entries, then withdraw the consent - recorded and every photo deleted
 */
final class OnlineMediaConsentInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    private const string UNKNOWN_ID = '018d0000-0000-0000-0000-0000000002ff';

    public function testReadsThenWithdrawsTheConsentOfOneEntry(): void
    {
        $browser = self::createClient();
        $uri = '/internal-api/competition-participants/' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '/online-media';

        $before = self::callInternalApi($browser, 'GET', $uri);
        self::assertResponseIsSuccessful();
        self::assertSame(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $before['competitionId']);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $before['playerId']);
        self::assertNull($before['consentWithdrawnAt']);
        self::assertSame(1, $before['media']);
        self::assertSame(182_000, $before['bytes']);
        self::assertIsArray($before['rounds']);
        self::assertCount(1, $before['rounds']);

        $deletion = self::callInternalApi($browser, 'DELETE', $uri);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $deletion['found']);
        self::assertSame(1, $deletion['deleted']);
        self::assertTrue($deletion['complete']);

        $after = self::callInternalApi($browser, 'GET', $uri);
        self::assertNotNull($after['consentWithdrawnAt']);
        self::assertSame(0, $after['media']);
        self::assertEquals(0, self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM online_entry_media WHERE online_entry_id = :entry',
            ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED],
        ));
    }

    public function testEveryEntryOfAPlayer(): void
    {
        $browser = self::createClient();
        $uri = '/internal-api/players/' . PlayerFixture::PLAYER_REGULAR . '/online-media';

        $before = self::callInternalApi($browser, 'GET', $uri);
        self::assertResponseIsSuccessful();
        self::assertIsArray($before['entries']);
        $ids = array_map(static fn (mixed $entry): mixed => is_array($entry) ? $entry['participantId'] : null, $before['entries']);
        // Only the entries with an online entry - the regular player's in-person events are not listed
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED], $ids);

        $deletion = self::callInternalApi($browser, 'DELETE', $uri);
        self::assertResponseIsSuccessful();
        self::assertTrue($deletion['complete']);
        self::assertIsArray($deletion['entries']);
        self::assertCount(1, $deletion['entries']);
    }

    public function testUnknownIdsAndTheToken(): void
    {
        $browser = self::createClient();

        self::callInternalApi($browser, 'GET', '/internal-api/competition-participants/' . self::UNKNOWN_ID . '/online-media');
        self::assertResponseStatusCodeSame(404);
        self::callInternalApi($browser, 'DELETE', '/internal-api/competition-participants/' . self::UNKNOWN_ID . '/online-media');
        self::assertResponseStatusCodeSame(404);
        self::callInternalApi($browser, 'DELETE', '/internal-api/players/' . self::UNKNOWN_ID . '/online-media');
        self::assertResponseStatusCodeSame(404);

        self::callInternalApi($browser, 'DELETE', '/internal-api/competition-participants/' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '/online-media', token: null);
        self::assertResponseStatusCodeSame(401);
    }
}
