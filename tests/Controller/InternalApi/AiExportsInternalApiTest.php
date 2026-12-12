<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\InternalApi\AiExportController;
use SpeedPuzzling\Web\Query\GetAiExportRows;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleTransferFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\NotificationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SearchQueryLogFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SoldSwappedItemFixture;
use SpeedPuzzling\Web\Value\AiExport;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\MetricConfidence;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\SuspiciousTimeCaseOrigin;
use SpeedPuzzling\Web\Value\SuspiciousTimeDecisionKind;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * docs/features/internal-api.md "AI exports": the scoped AI token, the NDJSON exports and - canary - what they must
 * never carry: e-mails, names, free text (save the searched text of `searches`, tied to nobody), secret puzzles,
 * suspicious times (in solves), guests, who decided.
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
        'market' => ['buyerId', 'completedAt', 'condition', 'currency', 'id', 'kind', 'listedAt', 'listingType', 'price', 'puzzleId', 'sellerId', 'status'],
        'catalogue' => ['addedAt', 'approved', 'artistIds', 'brandId', 'difficultyConfidence', 'difficultyScore', 'difficultyTier', 'hasEan', 'id', 'piecesCount', 'tagIds'],
        'decisions' => ['createdAt', 'decidedAt', 'fields', 'id', 'kind', 'outcome', 'puzzleId', 'puzzleIds', 'source', 'subjectId'],
        'notifications' => ['createdAt', 'id', 'playerId', 'readAt', 'type'],
        'pushes' => ['category', 'devices', 'id', 'notificationId', 'notificationType', 'openedAt', 'playerId', 'sentAt'],
    ];

    /** Codes that are no enum's values */
    private const array CODES = [
        'solo', 'pair', 'team', 'initial_lend', 'pass', 'return', 'day', 'month', 'year',
        'listing', 'sale', 'reserved', 'published', 'unpublished', 'completed',
        'time_verification', 'change_request', 'merge_request',
        'site_search', 'puzzle_search', 'web', 'ios', 'android', 'en', 'cs', 'de', 'es', 'fr', 'ja',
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

    public function testMarketListingsAndSales(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        $records = self::records($this->export($browser, 'market', self::AI_TOKEN));
        $byId = [];

        foreach ($records as $record) {
            self::assertIsString($record['id']);
            self::assertContains($record['kind'], ['listing', 'sale']);
            $byId[$record['id']] = $record;
        }

        self::assertCount(count($records), $byId, 'one record per listing and per sale');

        $listingCount = self::rowCount($database, 'SELECT COUNT(*) FROM sell_swap_list_item');
        self::assertCount($listingCount, array_filter($records, static fn (array $record): bool => $record['kind'] === 'listing'));

        $listing = $byId[SellSwapListItemFixture::SELLSWAP_01] ?? null;
        self::assertNotNull($listing);
        self::assertSame('listing', $listing['kind']);
        self::assertNull($listing['completedAt']);
        self::assertIsString($listing['listedAt']);
        self::assertContains($listing['condition'], array_column(PuzzleCondition::cases(), 'value'));

        // Sold to "Jane External", who has no account: the buyer is null, her name never leaves
        $toExternal = $byId[SoldSwappedItemFixture::SOLD_02] ?? null;
        self::assertNotNull($toExternal);
        self::assertSame('sale', $toExternal['kind']);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $toExternal['sellerId']);
        self::assertNull($toExternal['buyerId']);
        // A sale recorded before 2026-12-12 has neither the listing's date nor its condition
        self::assertNull($toExternal['listedAt']);
        self::assertNull($toExternal['condition']);
        self::assertSame('completed', $toExternal['status']);

        // A newer sale keeps its listing's date and condition (AI-92); `price` is the listing's price when it sold
        $sale = $byId[SoldSwappedItemFixture::SOLD_01] ?? null;
        self::assertNotNull($sale);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $sale['buyerId']);
        self::assertSame('like_new', $sale['condition']);
        self::assertIsString($sale['listedAt']);
        self::assertIsString($sale['completedAt']);
        self::assertLessThan($sale['completedAt'], $sale['listedAt']);
        self::assertEquals(25, $sale['price']);

        // A custom currency is the seller's own text - never exported; an ISO code is
        $database->executeStatement(
            "UPDATE player SET sell_swap_list_settings = :settings WHERE id = :id",
            ['settings' => json_encode(['currency' => 'custom', 'customCurrency' => 'Shells of the sea']), 'id' => PlayerFixture::PLAYER_PRIVATE],
        );
        $database->executeStatement(
            "UPDATE player SET sell_swap_list_settings = :settings WHERE id = :id",
            ['settings' => json_encode(['currency' => 'EUR']), 'id' => PlayerFixture::PLAYER_ADMIN],
        );
        $body = $this->export($browser, 'market', self::AI_TOKEN);
        self::assertStringNotContainsString('Shells of the sea', $body);
        self::assertStringNotContainsString('custom', $body);

        foreach (self::records($body) as $record) {
            if ($record['id'] === SoldSwappedItemFixture::SOLD_02) {
                self::assertNull($record['currency']);
            }

            if ($record['id'] === SoldSwappedItemFixture::SOLD_01) {
                self::assertSame('EUR', $record['currency']);
            }
        }

        // Neither side a registered player: left out
        $database->executeStatement('UPDATE sold_swapped_item SET seller_id = NULL, seller_name = :name WHERE id = :id', ['name' => 'Gone Seller', 'id' => SoldSwappedItemFixture::SOLD_02]);
        $body = $this->export($browser, 'market', self::AI_TOKEN);
        self::assertStringNotContainsString(SoldSwappedItemFixture::SOLD_02, $body);
        self::assertStringNotContainsString('Gone Seller', $body);
    }

    public function testCatalogueIsOnePuzzleEach(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        $records = self::records($this->export($browser, 'catalogue', self::AI_TOKEN));
        $byId = [];

        foreach ($records as $record) {
            self::assertIsString($record['id']);
            self::assertIsArray($record['tagIds']);
            self::assertIsArray($record['artistIds']);
            $byId[$record['id']] = $record;
        }

        // Every puzzle but the secret ones (the fixtures have a few)
        $now = self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s');
        $notSecret = self::rowCount(
            $database,
            'SELECT COUNT(*) FROM puzzle WHERE (hide_until IS NULL OR hide_until <= :now) AND (hide_image_until IS NULL OR hide_image_until <= :now)',
            ['now' => $now],
        );
        self::assertCount($notSecret, $byId);
        self::assertLessThan(self::rowCount($database, 'SELECT COUNT(*) FROM puzzle'), $notSecret, 'positive control: the fixtures have secret puzzles');

        // Artists in their order
        self::assertSame([ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO], $byId[PuzzleFixture::PUZZLE_4000]['artistIds'] ?? null);
        self::assertSame(1000, $byId[PuzzleFixture::PUZZLE_1000_01]['piecesCount'] ?? null);

        // Tags as they are linked
        /** @var array{puzzle_id: string, tag_id: string}|false $tagged */
        $tagged = $database->fetchAssociative('SELECT puzzle_id::text AS puzzle_id, tag_id::text AS tag_id FROM tag_puzzle LIMIT 1');

        if ($tagged !== false) {
            self::assertIsArray($byId[$tagged['puzzle_id']]['tagIds'] ?? null);
            self::assertContains($tagged['tag_id'], $byId[$tagged['puzzle_id']]['tagIds']);
        }
    }

    public function testDecisionsAreLabelsWithoutWhoOrWhat(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $decisionId = $this->insertTimeDecision($database, puzzleId: PuzzleFixture::PUZZLE_500_04, timeId: PuzzleSolvingTimeFixture::TIME_01);
        $database->executeStatement(
            "UPDATE puzzle_merge_request SET status = 'rejected', reviewed_at = '2026-12-01 10:00:00', rejection_reason = :reason WHERE id = :id",
            ['reason' => 'Not a valid change', 'id' => PuzzleReportFixture::MERGE_REQUEST_PENDING],
        );

        $records = self::records($this->export($browser, 'decisions', self::AI_TOKEN));
        $byId = [];

        foreach ($records as $record) {
            self::assertIsString($record['id']);
            $byId[$record['id']] = $record;
        }

        $verdict = $byId[$decisionId] ?? null;
        self::assertNotNull($verdict);
        self::assertSame('time_verification', $verdict['kind']);
        self::assertSame(PuzzleSolvingTimeFixture::TIME_01, $verdict['subjectId']);
        self::assertSame('trusted', $verdict['outcome']);

        $approved = $byId[PuzzleReportFixture::CHANGE_REQUEST_APPROVED] ?? null;
        self::assertNotNull($approved);
        self::assertSame('change_request', $approved['kind']);
        self::assertSame('approved', $approved['outcome']);
        self::assertSame(PuzzleFixture::PUZZLE_500_02, $approved['puzzleId']);
        self::assertSame(['name', 'piecesCount'], $approved['fields']);

        $rejected = $byId[PuzzleReportFixture::CHANGE_REQUEST_REJECTED] ?? null;
        self::assertNotNull($rejected);
        self::assertSame('rejected', $rejected['outcome']);
        self::assertSame(['name'], $rejected['fields']);

        // Pending requests are no decision yet
        self::assertArrayNotHasKey(PuzzleReportFixture::CHANGE_REQUEST_PENDING, $byId);
        self::assertArrayNotHasKey(PuzzleReportFixture::CHANGE_REQUEST_WITH_IMAGE, $byId);

        $merge = $byId[PuzzleReportFixture::MERGE_REQUEST_PENDING] ?? null;
        self::assertNotNull($merge);
        self::assertSame('merge_request', $merge['kind']);
        self::assertSame('rejected', $merge['outcome']);
        self::assertSame([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02], $merge['puzzleIds']);

        // A merge that reported a secret puzzle is left out whole
        $tomorrow = self::getContainer()->get(ClockInterface::class)->now()->modify('+1 day')->format('Y-m-d H:i:s');
        $database->executeStatement('UPDATE puzzle SET hide_until = :at WHERE id = :id', ['at' => $tomorrow, 'id' => PuzzleFixture::PUZZLE_500_02]);
        $body = $this->export($browser, 'decisions', self::AI_TOKEN);
        self::assertStringNotContainsString(PuzzleReportFixture::MERGE_REQUEST_PENDING, $body);
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_02, $body);
    }

    public function testNotificationsAreEveryNotification(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        $records = self::records($this->export($browser, 'notifications', self::AI_TOKEN));
        self::assertCount(self::rowCount($database, 'SELECT COUNT(*) FROM notification'), $records);

        $read = self::rowCount($database, 'SELECT COUNT(*) FROM notification WHERE read_at IS NOT NULL');
        self::assertCount($read, array_filter($records, static fn (array $record): bool => $record['readAt'] !== null));
    }

    public function testPushesAreEveryPushSentWithItsOpen(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        $records = self::records($this->export($browser, 'pushes', self::AI_TOKEN));
        self::assertCount(self::rowCount($database, 'SELECT COUNT(*) FROM sent_push'), $records);

        $byId = array_column($records, null, 'id');
        $opened = $byId[NotificationFixture::SENT_PUSH_OPENED];
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $opened['playerId']);
        self::assertSame('followed', $opened['category']);
        self::assertSame('SubscribedPlayerAddedTime', $opened['notificationType']);
        self::assertSame(NotificationFixture::NOTIFICATION_FIRST_ATTEMPT, $opened['notificationId']);
        self::assertSame(1, $opened['devices']);
        self::assertIsString($opened['openedAt']);
        self::assertGreaterThan($opened['sentAt'], $opened['openedAt']);

        // A chat message's push: no notification behind it, not opened
        $chat = $byId[NotificationFixture::SENT_PUSH_CHAT];
        self::assertSame('messages', $chat['category']);
        self::assertNull($chat['notificationType']);
        self::assertNull($chat['notificationId']);
        self::assertSame(2, $chat['devices']);
        self::assertNull($chat['openedAt']);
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
        $this->insertTimeDecision($database, puzzleId: $secretPuzzle);
        $this->insertTimeDecision($database, puzzleId: $secretPicture);

        $before = '';

        foreach (AiExport::cases() as $export) {
            $body = $this->export($browser, $export->value, self::AI_TOKEN);
            $before .= $body;

            // Every export about puzzles has the secret-to-be puzzle while it is not secret (fixtures: a listing and
            // a sale of it, the catalogue, a time decision about it)
            if (in_array($export, [AiExport::Market, AiExport::Catalogue, AiExport::Decisions], true)) {
                self::assertStringContainsString($secretPuzzle, $body, "positive control: {$export->value}");
            }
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
            // A listing's comment, a typed buyer, a rejection reason, a proposed name, a moderator's note and name
            'Perfect condition, only solved once',
            'Jane External',
            'Not a valid change',
            'Already Approved Name',
            'A moderator note',
            'Mod Erator',
            // Catalogue names: puzzle, brand, artist, tag
            'Puzzle 6',
            'Ravensburger',
            ArtistFixture::ARTIST_CLARA_NAME,
            'National Championship',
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

    /**
     * A suspicious-time decision as the recorder writes it - with a moderator's name and note that must never leave
     */
    private function insertTimeDecision(Connection $database, string $puzzleId, null|string $timeId = null): string
    {
        $id = Uuid::uuid7()->toString();
        $database->executeStatement(
            <<<SQL
INSERT INTO suspicious_time_decision (id, decision, decided_at, puzzle_id, time_id, tracker_id, case_id, reasons_shown, note, snapshot, decided_by_id, decided_by_name, decided_by_code)
VALUES (:id, 'trusted', '2026-12-01 10:00:00', :puzzle, :time, NULL, NULL, '[]', 'A moderator note', '{}', :decider, 'Mod Erator', 'moderat')
SQL,
            ['id' => $id, 'puzzle' => $puzzleId, 'time' => $timeId, 'decider' => PlayerFixture::PLAYER_ADMIN],
        );

        return $id;
    }

    /**
     * @param array<string, string> $parameters
     */
    private static function rowCount(Connection $database, string $sql, array $parameters = []): int
    {
        $count = $database->fetchOne($sql, $parameters);
        self::assertTrue(is_int($count) || is_string($count));

        return (int) $count;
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
        $codes = [
            ...self::CODES,
            ...array_column(ListingType::cases(), 'value'),
            ...array_column(PuzzleCondition::cases(), 'value'),
            ...array_column(MetricConfidence::cases(), 'value'),
            ...array_column(SuspiciousTimeDecisionKind::cases(), 'value'),
            ...array_column(SuspiciousTimeCaseOrigin::cases(), 'value'),
            ...array_column(PuzzleReportStatus::cases(), 'value'),
            ...array_column(PuzzleChangeRequestSource::cases(), 'value'),
            ...array_column(NotificationType::cases(), 'value'),
            ...array_column(PushCategory::cases(), 'value'),
        ];

        foreach ($record as $field => $value) {
            if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
                continue;
            }

            if (is_array($value)) {
                self::assertTrue(array_is_list($value), "{$export}.{$field}");

                foreach ($value as $item) {
                    self::assertIsString($item, "{$export}.{$field}");

                    if (str_ends_with($field, 'Ids')) {
                        self::assertTrue(Uuid::isValid($item), "{$export}.{$field} = {$item}");
                    } else {
                        self::assertSame('fields', $field, "{$export}.{$field}");
                        self::assertContains($item, array_column(PuzzleProposalField::cases(), 'value'), "{$export}.{$field}");
                    }
                }

                continue;
            }

            self::assertIsString($value, "{$export}.{$field}");

            // The one deliberate free text: what was typed into a search box, tied to no player (search-query-log.md)
            if ($export === 'searches' && $field === 'query') {
                continue;
            }

            if (str_ends_with($field, 'Id') || $field === 'id') {
                self::assertTrue(Uuid::isValid($value), "{$export}.{$field} = {$value}");
            } elseif (str_ends_with($field, 'At') || $field === 'at') {
                self::assertMatchesRegularExpression(self::ISO_UTC, $value, "{$export}.{$field}");
            } elseif ($field === 'currency') {
                self::assertMatchesRegularExpression('/^[A-Z]{3}$/', $value, "{$export}.{$field}");
            } else {
                self::assertContains($value, $codes, "{$export}.{$field}");
            }
        }
    }
}
