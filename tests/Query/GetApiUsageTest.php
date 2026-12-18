<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetApiUsage;
use SpeedPuzzling\Web\Query\GetAdminApiUsage;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\ApiCaller;
use SpeedPuzzling\Web\Value\ApiUsageFilter;
use SpeedPuzzling\Web\Value\ApiUsageMonth;
use SpeedPuzzling\Web\Value\ApiUsageWindow;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetApiUsageTest extends KernelTestCase
{
    private const string MONTH = '2026-09';

    private GetApiUsage $getApiUsage;
    private Connection $connection;
    private ApiUsageMonth $month;
    private ApiCaller $pat;
    private ApiCaller $app;
    private ApiCaller $machine;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->getApiUsage = $container->get(GetApiUsage::class);
        $this->connection = $container->get(Connection::class);
        $this->month = ApiUsageMonth::fromUserInput(self::MONTH, new DateTimeImmutable('2026-10-07 12:00:00 UTC'));

        $tokenId = Uuid::uuid7()->toString();
        $this->connection->insert('personal_access_token', [
            'id' => $tokenId,
            'player_id' => PlayerFixture::PLAYER_REGULAR,
            'name' => 'Spreadsheet',
            'token_hash' => hash('sha256', $tokenId),
            'token_prefix' => 'msp_pat_abcd',
            'fair_use_policy_accepted_at' => '2026-09-01 00:00:00',
            'created_at' => '2026-09-01 00:00:00',
        ]);

        $this->pat = ApiCaller::personalAccessToken($tokenId, PlayerFixture::PLAYER_REGULAR);
        $this->app = ApiCaller::oauth2User(OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, PlayerFixture::PLAYER_REGULAR);
        $this->machine = ApiCaller::oauth2Client(OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID);

        $this->insert($this->pat, '2026-09-01', 'GET /api/v1/me', '2xx', 10, 1000, peak: 4);
        $this->insert($this->pat, '2026-09-02', 'GET /api/v1/me', '2xx', 5, 500, peak: 2);
        $this->insert($this->pat, '2026-09-02', 'GET /api/v1/me/results', '4xx', 3, 30, peak: null);
        $this->insert($this->app, '2026-09-02', 'GET /api/v1/me/results', '2xx', 7, 70, peak: 7);
        $this->insert($this->machine, '2026-09-03', 'GET /api/v1/puzzles', '429', 2, 2, peak: 9);
        // Another month - never counted
        $this->insert($this->pat, '2026-10-01', 'GET /api/v1/me', '2xx', 100, 100, peak: 50);
    }

    public function testTotalsOfAPlayer(): void
    {
        $totals = $this->getApiUsage->totals(new ApiUsageFilter(playerId: PlayerFixture::PLAYER_REGULAR), $this->month);

        self::assertSame(25, $totals->requests);
        self::assertSame(3, $totals->failed);
        self::assertSame(0, $totals->tooManyRequests);
        self::assertSame(64, $totals->averageMs());
        self::assertSame(7, $totals->peakRequestsPerMinute);
        self::assertSame(12.0, $totals->failedPercent());
    }

    public function testAnAppIsSummedOverItsUsersAndItsOwnCalls(): void
    {
        $totals = $this->getApiUsage->totals(ApiUsageFilter::forApp(OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID), $this->month);

        self::assertSame(9, $totals->requests);
        self::assertSame(2, $totals->failed);
        self::assertSame(2, $totals->tooManyRequests);
        self::assertSame(9, $totals->peakRequestsPerMinute);
    }

    public function testDailyAndPerRequestType(): void
    {
        $filter = ApiUsageFilter::forCaller($this->pat);

        self::assertSame(
            ['2xx' => ['2026-09-01' => 10, '2026-09-02' => 5], '4xx' => ['2026-09-02' => 3]],
            $this->getApiUsage->daily($filter, $this->month, 'status_class'),
        );

        $operations = $this->getApiUsage->byOperation($filter, $this->month);
        self::assertCount(2, $operations);
        self::assertSame('GET /api/v1/me', $operations[0]->operation);
        self::assertSame(15, $operations[0]->requests);
        self::assertSame(100, $operations[0]->averageMs());
        self::assertSame(3, $operations[1]->failed);

        self::assertSame(['2xx' => 15, '4xx' => 3], $this->getApiUsage->byStatusClass($filter, $this->month));
        self::assertSame([$this->pat->key() => 18], $this->getApiUsage->requestsByCaller($filter, $this->month));
    }

    public function testRecentTotalsForTheEditProfilePage(): void
    {
        $recent = $this->getApiUsage->recentForPlayer(
            PlayerFixture::PLAYER_REGULAR,
            [OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID],
            new DateTimeImmutable('2026-10-01 12:00:00 UTC'),
        );

        // 30 days = 2 Sep - 1 Oct: 1 Sep falls out
        self::assertSame(108, $recent->personalAccessToken((string) $this->pat->personalAccessTokenId));
        self::assertSame(7, $recent->connectedApp(OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        self::assertSame(9, $recent->ownApp(OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        self::assertSame(0, $recent->ownApp('somebody-elses-app'));
    }

    public function testTheAdminOverviewGroupsCallersIntoAppsAndTokens(): void
    {
        $query = self::getContainer()->get(GetAdminApiUsage::class);
        // The app's registration names its owner
        $this->connection->executeStatement(
            "UPDATE oauth2_client_request SET status = 'approved', client_identifier = :client WHERE client_name = 'Test Confidential App'",
            ['client' => OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID],
        );
        // 28 Aug - 3 Sep: the October row falls out
        $window = ApiUsageWindow::fromUserInput('7', new DateTimeImmutable('2026-09-03 12:00:00 UTC'));

        $summary = $query->summary($window);
        self::assertSame(2, $summary->requestsToday);
        self::assertSame(15, $summary->requestsYesterday);
        self::assertSame(27, $summary->requests);
        // Disjoint: 429 is not an error
        self::assertSame(3, $summary->clientErrors);
        self::assertSame(2, $summary->rateLimited);
        self::assertSame(0, $summary->serverErrors);
        self::assertSame(11.1, $summary->errorPercent());
        self::assertSame(1, $summary->apps);
        self::assertSame(1, $summary->tokens);
        self::assertSame(1, $summary->playersThroughApps);
        self::assertEquals(new DateTimeImmutable('2026-09-03 12:00:00 UTC'), $summary->lastRequestAt);

        $users = $query->users($window);
        self::assertCount(2, $users);
        [$token, $app] = $users;

        self::assertFalse($token->isApp);
        self::assertSame('pat:' . $this->pat->personalAccessTokenId, $token->key);
        self::assertSame('Spreadsheet', $token->name);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $token->ownerName);
        self::assertSame(18, $token->requests);
        self::assertSame(3, $token->clientErrors);
        self::assertSame(4, $token->peakRequestsPerMinute);

        // The app's own client_credentials calls and its signed-in player in one row
        self::assertTrue($app->isApp);
        self::assertSame('app:' . OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, $app->key);
        self::assertSame(9, $app->requests);
        self::assertSame(1, $app->players);
        self::assertSame(2, $app->rateLimited);
        self::assertSame(0, $app->errors());
        self::assertSame(9, $app->peakRequestsPerMinute);
        self::assertNotNull($app->clientRequestId);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $app->ownerName);

        self::assertSame([
            $token->key => ['2026-09-01' => 10, '2026-09-02' => 8],
            $app->key => ['2026-09-02' => 7, '2026-09-03' => 2],
        ], $query->daily($window));

        $endpoints = $query->endpoints($window);
        self::assertSame(['GET /api/v1/me', 'GET /api/v1/me/results', 'GET /api/v1/puzzles'], array_map(static fn ($row): string => $row->operation, $endpoints));
        self::assertSame(2, $endpoints[1]->callers);

        // An app nobody registered through the form has no owner
        $this->insert(ApiCaller::oauth2Client(OAuth2ClientFixture::PUBLIC_CLIENT_ID), '2026-09-03', 'GET /api/v1/puzzles', '2xx', 1, 1, peak: 1);
        $unregistered = array_values(array_filter($query->users($window), static fn ($row): bool => $row->clientIdentifier === OAuth2ClientFixture::PUBLIC_CLIENT_ID));
        self::assertCount(1, $unregistered);
        self::assertNull($unregistered[0]->clientRequestId);
        self::assertNull($unregistered[0]->ownerName);
    }

    private function insert(ApiCaller $caller, string $day, string $operation, string $statusClass, int $requests, int $durationMs, null|int $peak): void
    {
        $this->connection->insert('api_usage_day', [
            'id' => Uuid::uuid7()->toString(),
            'day' => $day,
            'caller_key' => $caller->key(),
            'player_id' => $caller->playerId,
            'personal_access_token_id' => $caller->personalAccessTokenId,
            'oauth2_client_identifier' => $caller->oauth2ClientIdentifier,
            'operation' => $operation,
            'status_class' => $statusClass,
            'requests' => $requests,
            'duration_ms_total' => $durationMs,
        ]);

        if ($peak !== null) {
            $this->connection->insert('api_caller_day', [
                'id' => Uuid::uuid7()->toString(),
                'day' => $day,
                'caller_key' => $caller->key(),
                'player_id' => $caller->playerId,
                'personal_access_token_id' => $caller->personalAccessTokenId,
                'oauth2_client_identifier' => $caller->oauth2ClientIdentifier,
                'peak_requests_per_minute' => $peak,
                'last_request_at' => $day . ' 12:00:00+00',
            ]);
        }
    }
}
