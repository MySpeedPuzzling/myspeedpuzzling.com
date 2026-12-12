<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\InternalApi\AiExportController;
use SpeedPuzzling\Web\Query\GetAiExportRows;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleTransferFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SearchQueryLogFixture;
use SpeedPuzzling\Web\Value\AiExport;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * docs/features/internal-api.md "AI exports": the scoped AI token, the NDJSON exports and - canary - what they must
 * never carry: e-mails, names, free text (save the searched text of `searches`, tied to nobody), secret puzzles,
 * suspicious times, guests.
 */
final class AiExportsInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    private const string AI_TOKEN = 'test-internal-api-ai-token';

    /** The exact keys of each export's records - a new field is a decision, not an accident */
    private const array FIELDS = [
        'solves' => ['firstAttempt', 'id', 'kind', 'playerId', 'puzzleId', 'seconds', 'solvedAt', 'solvedAtPrecision', 'unboxed'],
        'shelf' => ['addedAt', 'playerId', 'puzzleId'],
        'wishes' => ['addedAt', 'playerId', 'puzzleId'],
        'lends' => ['at', 'fromPlayerId', 'id', 'puzzleId', 'toPlayerId', 'type'],
        'searches' => ['at', 'locale', 'platform', 'query', 'resultCount', 'signedIn', 'surface'],
    ];

    private const string ISO_UTC = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    public function testTheAiTokenOpensTheAiExportsOnly(): void
    {
        $browser = self::createClient();

        $this->export($browser, 'wishes', self::AI_TOKEN);
        self::assertResponseStatusCodeSame(200);

        // Anywhere else in the internal API it is refused - a read and a write alike, nothing written
        self::callInternalApi($browser, 'GET', '/internal-api/puzzle-difficulty-labels', token: self::AI_TOKEN);
        self::assertResponseStatusCodeSame(401);
        self::callInternalApi($browser, 'POST', '/internal-api/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW . '/mark-in-progress', [], token: self::AI_TOKEN);
        self::assertResponseStatusCodeSame(401);
        $status = self::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM feature_request WHERE id = :id', ['id' => FeatureRequestFixture::FEATURE_REQUEST_NEW]);
        self::assertNotSame('in_progress', $status);

        // The main token keeps working everywhere, the AI exports included
        $this->export($browser, 'wishes', self::INTERNAL_API_TOKEN);
        self::assertResponseStatusCodeSame(200);
        self::callInternalApi($browser, 'GET', '/internal-api/puzzle-difficulty-labels', token: self::INTERNAL_API_TOKEN);
        self::assertResponseStatusCodeSame(200);

        // No token, an empty one, a wrong one
        foreach ([null, '', 'nope'] as $token) {
            $this->export($browser, 'wishes', $token);
            self::assertResponseStatusCodeSame(401);
        }
    }

    public function testAnUnknownExportIsNotFound(): void
    {
        $browser = self::createClient();

        $this->export($browser, 'players', self::AI_TOKEN);
        self::assertResponseStatusCodeSame(404);
    }

    public function testParametersAreRefusedAndDotSegmentsLeaveNothingOpen(): void
    {
        $browser = self::createClient();

        $this->export($browser, 'solves?since=2026-01-01', self::AI_TOKEN);
        self::assertResponseStatusCodeSame(400);

        // The AI token's prefix check passes a dot segment - the router matches literally, so nothing is reached
        $browser->request('GET', '/internal-api/ai/../puzzle-difficulty-labels', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::AI_TOKEN]);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Every export read in chunks of 2 gives exactly what one default chunk gives - the keyset cursors neither skip
     * nor repeat a record (the fixtures never fill a default chunk)
     */
    public function testSmallChunksGiveTheSameRecords(): void
    {
        self::bootKernel();
        $rows = self::getContainer()->get(GetAiExportRows::class);

        foreach (AiExport::cases() as $export) {
            $whole = iterator_to_array($rows->rows($export), false);
            $chunked = iterator_to_array($rows->rows($export, 2), false);
            self::assertNotEmpty($whole, $export->value);
            self::assertSame($whole, $chunked, $export->value);
        }
    }

    public function testEveryExportIsNdjsonWithItsFieldsOnly(): void
    {
        $browser = self::createClient();

        foreach (AiExport::cases() as $export) {
            $body = $this->export($browser, $export->value, self::AI_TOKEN);
            self::assertResponseStatusCodeSame(200);
            self::assertResponseHeaderSame('Content-Type', AiExportController::CONTENT_TYPE);
            $cacheControl = $browser->getInternalResponse()->getHeader('Cache-Control');
            self::assertIsString($cacheControl);
            self::assertStringContainsString('no-store', $cacheControl);

            $records = self::records($body);
            self::assertNotEmpty($records, $export->value);

            foreach ($records as $record) {
                $fields = array_keys($record);
                sort($fields);
                self::assertSame(self::FIELDS[$export->value], $fields, $export->value);
                self::assertOnlyIdsTimesAndCodes($record, $export->value);
            }
        }
    }

    public function testSolvesAreOneRecordPerRegisteredPlayerWithoutSuspiciousTimes(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_01]);

        $solves = self::records($this->export($browser, 'solves', self::AI_TOKEN));

        $byTime = [];
        $keys = [];

        foreach ($solves as $solve) {
            self::assertIsString($solve['id']);
            self::assertIsString($solve['playerId']);
            $byTime[$solve['id']][] = $solve;
            $keys[] = $solve['id'] . '/' . $solve['playerId'];
        }

        self::assertCount(count(array_unique($keys)), $keys, '(id, playerId) is unique');
        self::assertArrayNotHasKey(PuzzleSolvingTimeFixture::TIME_01, $byTime, 'a suspicious time never leaves');

        // The pair of PLAYER_REGULAR and PLAYER_PRIVATE: one record per member
        $pair = $byTime[PuzzleSolvingTimeFixture::TIME_12] ?? [];
        $members = array_column($pair, 'playerId');
        sort($members);
        self::assertSame([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE], $members);
        self::assertSame(['pair', 'pair'], array_column($pair, 'kind'));
        self::assertSame(PuzzleFixture::PUZZLE_1000_01, $pair[0]['puzzleId']);

        $registeredIds = $database->fetchFirstColumn('SELECT id::text FROM player');

        foreach ($solves as $solve) {
            self::assertContains($solve['playerId'], $registeredIds, 'only registered players, never a guest');
            self::assertContains($solve['kind'], ['solo', 'pair', 'team']);
            self::assertTrue($solve['seconds'] === null || is_int($solve['seconds']));
        }
    }

    public function testShelfWishesAndLends(): void
    {
        $browser = self::createClient();

        $shelf = self::records($this->export($browser, 'shelf', self::AI_TOKEN));
        $pairs = array_map(static fn (array $item): string => self::text($item['playerId']) . '/' . self::text($item['puzzleId']), $shelf);
        self::assertCount(count(array_unique($pairs)), $pairs, 'one record per player and puzzle, whatever collections it sits in');
        self::assertContains(PlayerFixture::PLAYER_REGULAR . '/' . PuzzleFixture::PUZZLE_1500_01, $pairs);

        $wishes = self::records($this->export($browser, 'wishes', self::AI_TOKEN));
        self::assertNotEmpty($wishes);

        $toJaneDoe = null;

        foreach (self::records($this->export($browser, 'lends', self::AI_TOKEN)) as $lend) {
            self::assertContains($lend['type'], ['initial_lend', 'pass', 'return']);

            if ($lend['id'] === LentPuzzleTransferFixture::TRANSFER_02) {
                $toJaneDoe = $lend;
            }
        }

        // To "Jane Doe", who has no account: the side is null, her name never leaves
        self::assertNotNull($toJaneDoe);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $toJaneDoe['fromPlayerId']);
        self::assertNull($toJaneDoe['toPlayerId']);
    }

    /**
     * docs/features/search-query-log.md: what was typed, where and how it went - never who (no player id, no row id)
     */
    public function testSearchesCarryTheTypedTextAndNothingAboutThePerson(): void
    {
        $browser = self::createClient();

        $searches = self::records($this->export($browser, 'searches', self::AI_TOKEN));
        $byQuery = array_column($searches, null, 'query');

        self::assertSame([
            'at' => self::getContainer()->get(ClockInterface::class)->now()->modify('-2 days')->format('Y-m-d\TH:i:s\Z'),
            'query' => 'kočka v okně',
            'locale' => 'cs',
            'surface' => 'puzzle_search',
            'resultCount' => 0,
            'signedIn' => true,
            'platform' => 'ios',
        ], $byQuery['kočka v okně'] ?? null);
        self::assertArrayHasKey('wasgij christmas', $byQuery);
        self::assertStringNotContainsString(SearchQueryLogFixture::SEARCH_01, $this->export($browser, 'searches', self::AI_TOKEN));
    }

    /**
     * Canary: no e-mail, no name of a fixture player or a hand-typed borrower, no lending note or comment - and a
     * secret puzzle (or a puzzle with a secret picture) is in no export at all, while it was there a moment before.
     */
    public function testExportsCarryNoPersonalTextAndNoSecretPuzzle(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $secretPuzzle = PuzzleFixture::PUZZLE_1000_01;
        $secretPicture = PuzzleFixture::PUZZLE_1500_01;

        $before = '';

        foreach (AiExport::cases() as $export) {
            $before .= $this->export($browser, $export->value, self::AI_TOKEN);
        }

        self::assertStringContainsString($secretPuzzle, $before, 'positive control: the puzzle is exported while it is not secret');
        self::assertStringContainsString($secretPicture, $before, 'positive control');

        $tomorrow = self::getContainer()->get(ClockInterface::class)->now()->modify('+1 day')->format('Y-m-d H:i:s');
        $database->executeStatement('UPDATE puzzle SET hide_until = :at WHERE id = :id', ['at' => $tomorrow, 'id' => $secretPuzzle]);
        $database->executeStatement('UPDATE puzzle SET hide_image_until = :at WHERE id = :id', ['at' => $tomorrow, 'id' => $secretPicture]);

        $forbidden = [
            PlayerFixture::PLAYER_REGULAR_NAME,
            PlayerFixture::PLAYER_WITH_FAVORITES_NAME,
            PlayerFixture::PLAYER_WITH_STRIPE_NAME,
            'Jane Smith',
            'Admin User',
            'Jane Doe',
            'Handle with care',
            $secretPuzzle,
            $secretPicture,
        ];

        foreach (AiExport::cases() as $export) {
            $body = $this->export($browser, $export->value, self::AI_TOKEN);
            self::assertResponseStatusCodeSame(200);
            self::assertDoesNotMatchRegularExpression('/[^\s"@]+@[^\s"@]+\.[a-z]{2,}/i', $body, "{$export->value}: no e-mail");

            foreach ($forbidden as $text) {
                self::assertStringNotContainsString($text, $body, "{$export->value} carries {$text}");
            }
        }
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private function export(KernelBrowser $browser, string $name, null|string $token): string
    {
        $browser->request('GET', '/internal-api/ai/exports/' . $name, server: $token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        return (string) $browser->getInternalResponse()->getContent();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function records(string $body): array
    {
        $records = [];

        foreach (explode("\n", $body) as $line) {
            if ($line === '') {
                continue;
            }

            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($record, $line);
            /** @var array<string, mixed> $record */
            $records[] = $record;
        }

        return $records;
    }

    /**
     * Every value is an id, a UTC timestamp, a number, a flag, null or one of a few codes - no room for any text
     *
     * @param array<string, mixed> $record
     */
    private static function assertOnlyIdsTimesAndCodes(array $record, string $export): void
    {
        foreach ($record as $field => $value) {
            if ($value === null || is_bool($value) || is_int($value)) {
                continue;
            }

            self::assertIsString($value, "{$export}.{$field}");

            // The one deliberate free text: what was typed into a search box, tied to no player (search-query-log.md)
            if ($export === 'searches' && $field === 'query') {
                continue;
            }

            if (str_ends_with($field, 'Id') || $field === 'id') {
                self::assertTrue(Uuid::isValid($value), "{$export}.{$field} = {$value}");
            } elseif (in_array($field, ['solvedAt', 'addedAt', 'at'], true)) {
                self::assertMatchesRegularExpression(self::ISO_UTC, $value, "{$export}.{$field}");
            } else {
                self::assertContains($value, ['solo', 'pair', 'team', 'initial_lend', 'pass', 'return', 'day', 'month', 'year', 'site_search', 'puzzle_search', 'web', 'ios', 'android', 'en', 'cs', 'de', 'es', 'fr', 'ja'], "{$export}.{$field}");
            }
        }
    }
}
