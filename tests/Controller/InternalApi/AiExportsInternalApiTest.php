<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\InternalApi\AiExportController;
use SpeedPuzzling\Web\Query\GetAiExportRows;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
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
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\AiExport;
use SpeedPuzzling\Web\Value\DifficultySource;
use SpeedPuzzling\Web\Value\ImageKind;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\MetricConfidence;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PaceSource;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\SuspiciousTimeCaseOrigin;
use SpeedPuzzling\Web\Value\SuspiciousTimeDecisionKind;
use SpeedPuzzling\Web\Value\TimePredictionMethod;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * docs/features/internal-api.md "AI exports": the scoped AI token, the NDJSON exports and - canary - what they must
 * never carry: e-mails, names, free text (save the searched text of `searches`, tied to nobody), secret puzzles,
 * suspicious and unfinished results (in solves and predictions), guests, who decided.
 */
final class AiExportsInternalApiTest extends WebTestCase
{
    use BoxOfferSeeding;
    use InternalApiRequests;

    private const string AI_TOKEN = 'test-internal-api-ai-token';

    /** The exact keys of each export's records - a new field is a decision, not an accident */
    private const array FIELDS = [
        'solves' => ['firstAttempt', 'id', 'kind', 'playerId', 'puzzleId', 'seconds', 'solvedAt', 'solvedAtPrecision', 'unboxed'],
        'shelf' => ['addedAt', 'playerId', 'puzzleId'],
        'wishes' => ['addedAt', 'playerId', 'puzzleId'],
        'lends' => ['at', 'fromPlayerId', 'id', 'puzzleId', 'toPlayerId', 'type'],
        'searches' => ['at', 'locale', 'platform', 'query', 'resultCount', 'signedIn', 'surface'],
        'market' => ['buyerId', 'completedAt', 'condition', 'currency', 'id', 'kind', 'listedAt', 'listingType', 'price', 'puzzleId', 'puzzleIds', 'sellerId', 'status'],
        'catalogue' => ['addedAt', 'approved', 'artistIds', 'brandId', 'difficultyConfidence', 'difficultyScore', 'difficultyTier', 'hasEan', 'id', 'piecesCount', 'tagIds'],
        'decisions' => ['createdAt', 'decidedAt', 'fields', 'id', 'kind', 'outcome', 'puzzleId', 'puzzleIds', 'source', 'subjectId'],
        'notifications' => ['createdAt', 'id', 'playerId', 'readAt', 'type'],
        'pushes' => ['category', 'devices', 'id', 'notificationId', 'notificationType', 'openedAt', 'playerId', 'sentAt'],
        'predictions' => ['actualSeconds', 'basis', 'computedAt', 'difficultySource', 'difficultyUsed', 'firstAttempt', 'id', 'imageKind', 'imageModel', 'imageModelVersion', 'kIndices', 'kind', 'method', 'modelVersion', 'paceSource', 'playerId', 'predictable', 'predictedSeconds', 'predictor', 'priorLog', 'puzzleId', 'range50High', 'range50Low', 'range80High', 'range80Low', 'resultsTogether', 'rough', 'shown', 'solvedAt', 'source', 'timeId', 'unboxed', 'windowBucket'],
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
        $this->insertPredictions(self::getContainer()->get(Connection::class));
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
        $this->insertPredictions(self::getContainer()->get(Connection::class));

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
     * docs/features/multi-box/README.md "Around an offer of a box": one price for all its puzzles, none at all with a secret one
     */
    public function testAWholeBoxIsOneRecordWithAllItsPuzzles(): void
    {
        $browser = self::createClient();
        $cats = $this->seedPuzzle(1000, 'Wombat Meadow');
        $dogs = $this->seedPuzzle(500, 'Bilby Station');
        $secret = $this->seedPuzzle(500, 'Numbat Lighthouse', hideUntil: new DateTimeImmutable('2099-01-01'));
        $offer = $this->seedBoxOffer(PlayerFixture::PLAYER_REGULAR, [$cats, $dogs], 'Bandicoot Days');
        $sale = $this->seedBoxSale(PlayerFixture::PLAYER_REGULAR, [$dogs, $cats], boxName: 'Bandicoot Days');
        $notYet = [
            $this->seedBoxOffer(PlayerFixture::PLAYER_ADMIN, [$cats, $secret], 'Bandicoot Days'),
            $this->seedBoxSale(PlayerFixture::PLAYER_ADMIN, [$cats, $secret], boxName: 'Bandicoot Days'),
        ];

        $body = $this->export($browser, 'market', self::AI_TOKEN);
        self::assertStringNotContainsString('Bandicoot', $body, 'never the name a seller gave it');
        $byId = array_column(self::records($body), null, 'id');

        self::assertSame([$cats, $dogs], $byId[$offer]['puzzleIds'] ?? null);
        self::assertSame($cats, $byId[$offer]['puzzleId']);
        self::assertSame([$dogs, $cats], $byId[$sale]['puzzleIds'] ?? null);
        self::assertNull($byId[SellSwapListItemFixture::SELLSWAP_01]['puzzleIds'] ?? null);
        self::assertSame([], array_intersect_key($byId, array_flip($notYet)));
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
     * Every stored prediction of a non-suspicious finished result, with its outcome; `shown` only for the numbers the
     * result page showed (docs/features/internal-api.md "AI exports", `predictions`)
     */
    public function testPredictionsAreEveryStoredPredictionWithItsOutcome(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $ids = $this->insertPredictions($database);
        $database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_01]);
        $database->executeStatement('UPDATE puzzle_solving_time SET pieces_placed = 100, seconds_to_solve = NULL WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_04]);

        $byId = [];

        foreach (self::records($this->export($browser, 'predictions', self::AI_TOKEN)) as $record) {
            $byId[self::text($record['id'])] = $record;
        }

        self::assertArrayNotHasKey($ids['suspicious'], $byId, 'a suspicious time\'s prediction never leaves');
        self::assertArrayNotHasKey($ids['unfinished'], $byId, 'an unfinished result\'s prediction never leaves');
        self::assertCount(5, $byId);

        // The shown candidate prediction of a solo first try, next to its outcome
        $shown = $byId[$ids['shown']];
        self::assertSame(PuzzleSolvingTimeFixture::TIME_02, $shown['timeId']);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $shown['puzzleId']);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $shown['playerId']);
        self::assertSame('solo', $shown['kind']);
        self::assertSame('candidate', $shown['predictor']);
        self::assertSame(7, $shown['modelVersion']);
        self::assertSame('live', $shown['source']);
        self::assertTrue($shown['shown']);
        self::assertSame(1600, $shown['predictedSeconds']);
        self::assertSame([1450, 1750, 1300, 1950], [$shown['range50Low'], $shown['range50High'], $shown['range80Low'], $shown['range80High']]);
        self::assertSame(1500, $shown['actualSeconds']);
        self::assertTrue($shown['firstAttempt']);
        self::assertSame(1.05, $shown['difficultyUsed']);
        self::assertSame(12, $shown['kIndices']);
        self::assertSame('own', $shown['paceSource']);
        self::assertSame('2026-12-01T10:00:00Z', $shown['computedAt']);
        self::assertNull($shown['rough']);

        // The statistical model's side row of the same time and an image row: not what was shown
        self::assertFalse($byId[$ids['statistical']]['shown']);
        self::assertSame('reconstructed', $byId[$ids['statistical']]['source']);
        self::assertFalse($byId[$ids['image']]['shown']);
        self::assertSame('ridge-siglip2-dinov2', $byId[$ids['image']]['imageModel']);
        self::assertSame('flat', $byId[$ids['image']]['imageKind']);

        // A prior-only prediction of the shown model, shown as "not predictable": stored, never shown
        $priorOnly = $byId[$ids['priorOnly']];
        self::assertTrue($priorOnly['predictable']);
        self::assertSame(0, $priorOnly['kIndices']);
        self::assertFalse($priorOnly['shown']);

        // The pair's shown prediction: no player (the line-up is in solves), rough and basis as stored
        $pair = $byId[$ids['group']];
        self::assertSame(PuzzleSolvingTimeFixture::TIME_12, $pair['timeId']);
        self::assertSame('pair', $pair['kind']);
        self::assertSame('group_shown', $pair['predictor']);
        self::assertNull($pair['playerId']);
        self::assertTrue($pair['shown']);
        self::assertFalse($pair['rough']);
        self::assertSame('together', $pair['basis']);
        self::assertSame(2, $pair['resultsTogether']);
        self::assertSame(3600, $pair['actualSeconds']);
    }

    /**
     * Canary: no e-mail, no name of a fixture player or a hand-typed borrower, no lending note or comment - and a
     * secret puzzle (or a puzzle with a secret picture) is in no export at all, while it was there a moment before.
     */
    public function testExportsCarryNoPersonalTextAndNoSecretPuzzle(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $this->insertPredictions($database);
        $secretPuzzle = PuzzleFixture::PUZZLE_1000_01;
        $secretPicture = PuzzleFixture::PUZZLE_1500_01;
        $this->insertTimeDecision($database, puzzleId: $secretPuzzle);
        $this->insertTimeDecision($database, puzzleId: $secretPicture);

        $before = '';

        foreach (AiExport::cases() as $export) {
            $body = $this->export($browser, $export->value, self::AI_TOKEN);
            $before .= $body;

            // Every export about puzzles has the secret-to-be puzzle while it is not secret (fixtures: a listing and
            // a sale of it, the catalogue, a time decision about it, the pair's prediction of TIME_12)
            if (in_array($export, [AiExport::Market, AiExport::Catalogue, AiExport::Decisions, AiExport::Predictions], true)) {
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
     * Side-by-side predictions as the predictors write them (the fixtures have none): TIME_02 (solo, shown v7 candidate)
     * with its shown, statistical and image rows; TIME_03 whose shown prediction was "not predictable" while the side row
     * holds a prior-only one; TIME_01 and TIME_04 (made suspicious / unfinished by a test); the pair TIME_12's group_shown.
     *
     * @return array{shown: string, statistical: string, image: string, priorOnly: string, suspicious: string, unfinished: string, group: string}
     */
    private function insertPredictions(Connection $database): array
    {
        $database->executeStatement(
            "UPDATE puzzle_solving_time SET predictable = true, prediction_method = 'statistical', predicted_seconds = 1600, predicted_range_low_seconds = 1450, predicted_range_high_seconds = 1750, predicted_range80_low_seconds = 1300, predicted_range80_high_seconds = 1950, prediction_source = 'live', prediction_computed_at = TIMESTAMP '2026-12-01 10:00:00', prediction_model_version = 7 WHERE id = :id",
            ['id' => PuzzleSolvingTimeFixture::TIME_02],
        );
        $database->executeStatement(
            "UPDATE puzzle_solving_time SET predictable = false, prediction_source = 'reconstructed', prediction_computed_at = TIMESTAMP '2026-12-01 10:00:00', prediction_model_version = 7 WHERE id = :id",
            ['id' => PuzzleSolvingTimeFixture::TIME_03],
        );

        $rows = [
            'shown' => [PuzzleSolvingTimeFixture::TIME_02, 'candidate', 7, 'live', 1600, 12, null, null],
            'statistical' => [PuzzleSolvingTimeFixture::TIME_02, 'statistical', 3, 'reconstructed', 1700, 12, null, null],
            'image' => [PuzzleSolvingTimeFixture::TIME_02, 'image', 3, 'reconstructed', 1800, 12, 'ridge-siglip2-dinov2', 'flat'],
            'priorOnly' => [PuzzleSolvingTimeFixture::TIME_03, 'candidate', 7, 'reconstructed', 2000, 0, null, null],
            'suspicious' => [PuzzleSolvingTimeFixture::TIME_01, 'statistical', 3, 'reconstructed', 1900, 12, null, null],
            'unfinished' => [PuzzleSolvingTimeFixture::TIME_04, 'statistical', 3, 'reconstructed', 2500, 12, null, null],
        ];
        $ids = array_map(static fn (): string => Uuid::uuid7()->toString(), $rows);

        foreach ($rows as $key => [$timeId, $predictor, $version, $source, $seconds, $k, $imageModel, $imageKind]) {
            $database->executeStatement(
                <<<SQL
INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, source, predictable, method, predicted_seconds, range50_low, range50_high, range80_low, range80_high, difficulty_used, difficulty_source, k_indices, pace_source, prior_log, window_bucket, image_model, image_model_version, image_kind, computed_at)
VALUES (:id, :time, :predictor, :version, :source, true, 'statistical', :seconds, :low50, :high50, :low80, :high80, 1.05, :difficultySource, :k, 'own', 0.04, 'first|e3-9|u1|solves|3', :imageModel, :imageVersion, :imageKind, TIMESTAMP '2026-12-01 10:00:00')
SQL,
                [
                    'id' => $ids[$key],
                    'time' => $timeId,
                    'predictor' => $predictor,
                    'version' => $version,
                    'source' => $source,
                    'seconds' => $seconds,
                    'low50' => $seconds - 150,
                    'high50' => $seconds + 150,
                    'low80' => $seconds - 300,
                    'high80' => $seconds + 350,
                    'difficultySource' => $k === 0 ? 'shrunk' : ($imageModel !== null ? 'image' : 'solves'),
                    'k' => $k,
                    'imageModel' => $imageModel,
                    'imageVersion' => $imageModel !== null ? '1.3.0' : null,
                    'imageKind' => $imageKind,
                ],
            );
        }

        $ids['group'] = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, source, predictable, method, predicted_seconds, range50_low, range50_high, range80_low, range80_high, difficulty_source, window_bucket, rough, basis, results_together, fingerprint, computed_at)
            VALUES (:id, :time, 'group_shown', 2, 'live', true, 'statistical', 3333, 3100, 3500, 2900, 3800, 'solves', 'firm', false, 'together', 2, 'canary', " . TestClock::SQL_NOW . ')',
            ['id' => $ids['group'], 'time' => PuzzleSolvingTimeFixture::TIME_12],
        );

        return $ids;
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
            ...array_column(PredictorKind::cases(), 'value'),
            ...array_column(TimePredictionSource::cases(), 'value'),
            ...array_column(TimePredictionMethod::cases(), 'value'),
            ...array_column(DifficultySource::cases(), 'value'),
            ...array_column(PaceSource::cases(), 'value'),
            ...array_column(LineUpEstimateBasis::cases(), 'value'),
            ...array_column(ImageKind::cases(), 'value'),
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
            } elseif ($export === 'predictions' && $field === 'windowBucket') {
                // WindowBucket::key(): short codes joined by | (e.g. first|e3-9|u1|solves|3, w|c2|pieces_500|g1_3m)
                self::assertMatchesRegularExpression('/^[a-z0-9_+\-]+(\|[a-z0-9_+\-]+)*$/', $value, "{$export}.{$field}");
            } elseif ($export === 'predictions' && $field === 'imageModel') {
                self::assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $value, "{$export}.{$field}");
            } elseif ($export === 'predictions' && $field === 'imageModelVersion') {
                self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $value, "{$export}.{$field}");
            } else {
                self::assertContains($value, $codes, "{$export}.{$field}");
            }
        }
    }
}
