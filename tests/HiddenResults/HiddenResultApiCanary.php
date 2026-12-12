<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The API surface of hidden results (GET /api/v1/me/hidden-results, docs/features/hidden-results.md §16) for the
 * cross-feature canaries (BlocklistCanaryTest, PrivateProfileCanaryTest, DraftCanaryTest): a waiting result saved the
 * way a client saves it, and a co-puzzler's list read back with their own token.
 */
final class HiddenResultApiCanary
{
    /**
     * @param list<string> $coPuzzlerIds registered co-puzzlers, by id
     * @param array<string, mixed> $extra more create fields (e.g. hidden_until_round_id instead of the default moment)
     * @return string the id the result will have
     */
    public static function saveWaiting(KernelBrowser $browser, Connection $connection, string $trackerId, array $coPuzzlerIds, array $extra = []): string
    {
        $groupPlayers = [];

        foreach ($coPuzzlerIds as $coPuzzlerId) {
            $code = $connection->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $coPuzzlerId]);
            Assert::assertIsString($code);
            $groupPlayers[] = '#' . $code;
        }

        $input = $extra + [
            'puzzle_id' => PuzzleFixture::PUZZLE_1500_02,
            'time' => '1:20:00',
            'group_players' => $groupPlayers,
        ];

        if (array_key_exists('hidden_until_round_id', $input) === false) {
            $input['hidden_until'] = '2026-10-16T08:00:00+00:00';
        }

        $browser->restart();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, $trackerId));
        $browser->request('POST', '/api/v1/me/solving-times', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($input));
        Assert::assertSame(201, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $created = json_decode((string) $browser->getResponse()->getContent(), true);
        Assert::assertIsArray($created);
        Assert::assertIsString($created['time_id']);

        return $created['time_id'];
    }

    /**
     * The raw answer of the player's own list
     */
    public static function listOf(KernelBrowser $browser, string $playerId): string
    {
        $browser->restart();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, $playerId));
        $browser->request('GET', '/api/v1/me/hidden-results');
        Assert::assertSame(200, $browser->getResponse()->getStatusCode());

        return (string) $browser->getResponse()->getContent();
    }
}
