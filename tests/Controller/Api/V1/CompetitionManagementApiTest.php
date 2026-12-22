<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Api\V1;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use SpeedPuzzling\Web\Tests\OpenApiAssertions;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryApiUsageCounter;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\OAuth2Scope;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * API v1 competition management (docs/features/api/README.md "Competition management"): the organisers' read of their
 * rounds with the secret puzzles, "Reveal now" and the round stopwatch - through the website's messages, for the
 * competition's organisers only (PAT or an OAuth2 user token with competitions:write), never revealing more than the
 * website would.
 *
 * COMPETITION_API is created by PLAYER_ADMIN (an organiser by being its creator); ROUND_FUTURE starts in 5 days and
 * keeps "API Hidden Entirely" secret.
 */
final class CompetitionManagementApiTest extends WebTestCase
{
    use ImageUrlAssertions;
    use OpenApiAssertions;
    use ReadsRoundAutomaticReveal;

    private const string COMPETITION = CompetitionApiFixture::COMPETITION_API;
    private const string ROUND = CompetitionApiFixture::ROUND_FUTURE;
    private const string ORGANISER = PlayerFixture::PLAYER_ADMIN;
    private const string SECRET_NAME = 'Stopwatch Secret Lighthouse';
    private const string FIXTURE_SECRET_NAME = 'API Hidden Entirely';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
    }

    public function testTheScopeRoleIsTheOneTheSecurityExpressionNames(): void
    {
        self::assertStringContainsString("is_granted('" . OAuth2Scope::CompetitionsWrite->role() . "')", ManagedCompetitionAccess::SECURITY);
        self::assertTrue(OAuth2Scope::CompetitionsWrite->requiresUserContext());
    }

    public function testWithoutATokenItIs401(): void
    {
        $this->browser->request('GET', $this->roundsUrl());
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        $this->postJson($this->stopwatchUrl('start'), []);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testAUserTokenWithoutTheScopeIs403EvenForTheOrganiser(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $this->asOAuth2(self::ORGANISER, ['profile:read', 'results:read', 'solving-times:write']);

        $this->browser->request('GET', $this->roundsUrl());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringNotContainsString(self::SECRET_NAME, $this->content());

        $this->postJson($this->revealUrl($roundPuzzleId), ['confirm' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertNull($this->revealAt($roundPuzzleId));

        // The same 403 for a competition that does not exist - the scope is checked before any id
        $this->browser->request('GET', '/api/v1/competitions/' . Uuid::uuid7()->toString() . '/manage/rounds');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAClientCredentialsTokenIsRefusedEvenWithTheScope(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        OAuth2TestHelper::addBearerToken($this->browser, OAuth2TestHelper::createAccessToken(
            $this->browser,
            OAuth2ClientFixture::WRITE_CLIENT_ID,
            OAuth2ClientFixture::WRITE_CLIENT_ID,
            ['profile:read', 'competitions:write'],
        ));

        $this->browser->request('GET', $this->roundsUrl());
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringNotContainsString(self::SECRET_NAME, $this->content());

        $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true, 'expected_round_puzzle_ids' => [$roundPuzzleId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertNull($this->revealAt($roundPuzzleId));
        self::assertNull($this->stopwatchStatus());
    }

    public function testANonOrganiserGetsTheSame404AsForAnUnknownCompetitionAndLearnsNothing(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        $unknown = Uuid::uuid7()->toString();

        foreach ([$this->roundsUrl(), '/api/v1/competitions/' . $unknown . '/manage/rounds', '/api/v1/competitions/not-a-uuid/manage/rounds'] as $url) {
            $this->browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
            self::assertStringNotContainsString(self::SECRET_NAME, $this->content());
            self::assertStringNotContainsString(self::FIXTURE_SECRET_NAME, $this->content());
            self::assertStringNotContainsString($roundPuzzleId, $this->content());
        }

        // Even without the confirmation: 404 before any 409 - nothing about the puzzle's state
        foreach ([[], ['confirm' => true, 'confirm_held_by_another_round' => true]] as $body) {
            $this->postJson($this->revealUrl($roundPuzzleId), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        $this->postJson('/api/v1/competitions/' . self::COMPETITION . '/manage/round-puzzles/' . Uuid::uuid7()->toString() . '/reveal', ['confirm' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true, 'expected_round_puzzle_ids' => [$roundPuzzleId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->postJson($this->stopwatchUrl('reset'), ['confirm' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        self::assertNull($this->revealAt($roundPuzzleId));
        self::assertNull($this->stopwatchStatus());
    }

    public function testAnAdminWhoDoesNotOrganiseTheEventGets404(): void
    {
        $this->asPat(PlayerFixture::PLAYER_ADMIN);

        $this->browser->request('GET', '/api/v1/competitions/' . CompetitionFixture::COMPETITION_UNAPPROVED . '/manage/rounds');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testTheOrganiserOfAnUnapprovedEventManagesIt(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/api/v1/competitions/' . CompetitionFixture::COMPETITION_UNAPPROVED . '/manage/rounds');
        self::assertResponseIsSuccessful();
        self::assertSame(CompetitionFixture::COMPETITION_UNAPPROVED, $this->json()['competition_id']);
    }

    public function testARoundOfAnotherCompetitionIs404(): void
    {
        $this->asPat(self::ORGANISER);

        $this->postJson('/api/v1/competitions/' . CompetitionFixture::COMPETITION_UNAPPROVED . '/manage/rounds/' . self::ROUND . '/stopwatch/start', []);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // Managing one event does not open another one's round through its id
        $this->addMaintainer(PlayerFixture::PLAYER_REGULAR, CompetitionFixture::COMPETITION_UNAPPROVED);
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $this->postJson('/api/v1/competitions/' . CompetitionFixture::COMPETITION_UNAPPROVED . '/manage/rounds/' . self::ROUND . '/stopwatch/start', []);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertNull($this->stopwatchStatus());
    }

    public function testTheOrganiserReadsTheRoundsWithTheSecretPuzzles(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $this->asPat(self::ORGANISER);

        $this->browser->request('GET', $this->roundsUrl());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        $body = $this->json();
        self::assertSame(self::COMPETITION, $body['competition_id']);
        $round = $this->round($body, self::ROUND);
        self::assertSame('Future Round', $round['name']);
        self::assertSame(60, $round['minutes_limit']);
        self::assertSame('solo', $round['category']);
        self::assertIsArray($round['stopwatch']);
        self::assertNull($round['stopwatch']['status']);
        self::assertSame([$roundPuzzleId], $round['reveals_on_stopwatch_start']);

        $puzzle = $this->puzzle($round, $roundPuzzleId);
        self::assertSame(self::SECRET_NAME, $puzzle['name']);
        self::assertTrue($puzzle['secret']);
        self::assertTrue($puzzle['hidden']);
        self::assertTrue($puzzle['waits_for_stopwatch_start']);
        self::assertSame('stopwatch', $puzzle['reveal_mode']);
        self::assertSame('entirely', $puzzle['hide_mode']);
        self::assertNull($puzzle['reveals_at']);
        self::assertSame('hidden', $puzzle['status']);
        self::assertFalse($puzzle['held_by_another_round']);

        // The fixture's automatic secret puzzle is listed too, not waiting for the stopwatch
        $names = array_map(static fn (array $p): mixed => $p['name'], $this->puzzles($round));
        self::assertContains(self::FIXTURE_SECRET_NAME, $names);
        // Its picture too: organisers see it before the reveal, the URL with the path
        self::assertImage(CompetitionApiFixture::IMAGE_HIDDEN_ENTIRELY, $this->puzzle($round, $this->fixtureSecretRoundPuzzleId()));
    }

    public function testAMaintainerWithAnOAuth2TokenAndTheScopeManagesIt(): void
    {
        $this->addMaintainer(PlayerFixture::PLAYER_WITH_FAVORITES, self::COMPETITION);
        $this->asOAuth2(PlayerFixture::PLAYER_WITH_FAVORITES, ['profile:read', 'competitions:write']);

        $this->browser->request('GET', $this->roundsUrl());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::FIXTURE_SECRET_NAME, $this->content());
    }

    public function testRevealNowNeedsTheConfirmationAndIsIdempotent(): void
    {
        $roundPuzzleId = $this->fixtureSecretRoundPuzzleId();
        $this->asPat(self::ORGANISER);

        foreach ([[], ['confirm' => false]] as $body) {
            $this->postJson($this->revealUrl($roundPuzzleId), $body);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertSame('/errors/confirmation_required', $this->json()['type']);
        }

        self::assertNull($this->revealAt($roundPuzzleId));
        self::assertCount(0, self::hub()->getPublishedUpdates());

        $this->postJson($this->revealUrl($roundPuzzleId), ['confirm' => true]);

        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame('revealed', $body['outcome']);
        self::assertIsArray($body['round']);
        $puzzle = $this->puzzle($body['round'], $roundPuzzleId);
        self::assertFalse($puzzle['hidden']);
        self::assertSame('revealed', $puzzle['status']);
        self::assertImage(CompetitionApiFixture::IMAGE_HIDDEN_ENTIRELY, $puzzle);
        $revealedAt = $this->revealAt($roundPuzzleId);
        self::assertNotNull($revealedAt);

        // The reveal push - the round's results pages fetch it again
        $updates = self::hub()->getPublishedUpdates();
        self::assertCount(1, $updates);
        self::assertSame([OfficialResultsLiveUpdates::topic(self::ROUND), OfficialResultsLiveUpdates::refereesTopic(self::ROUND)], $updates[0]->getTopics());

        // A repeat changes nothing - its moment stays
        $this->postJson($this->revealUrl($roundPuzzleId), ['confirm' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame('already_revealed', $this->json()['outcome']);
        self::assertSame($revealedAt, $this->revealAt($roundPuzzleId));
        self::assertCount(0, self::hub()->getPublishedUpdates());
    }

    public function testRevealNowOfAPuzzleAnotherRoundHoldsNeedsItsOwnConfirmation(): void
    {
        $roundPuzzleId = $this->fixtureSecretRoundPuzzleId();
        $this->anotherRoundHolds(CompetitionApiFixture::PUZZLE_HIDDEN_ENTIRELY);
        $this->asPat(self::ORGANISER);

        $this->browser->request('GET', $this->roundsUrl());
        self::assertTrue($this->puzzle($this->round($this->json(), self::ROUND), $roundPuzzleId)['held_by_another_round']);

        $this->postJson($this->revealUrl($roundPuzzleId), ['confirm' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/errors/held_by_another_round', $this->json()['type']);
        self::assertNull($this->revealAt($roundPuzzleId));

        $this->postJson($this->revealUrl($roundPuzzleId), ['confirm' => true, 'confirm_held_by_another_round' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame('revealed', $this->json()['outcome']);
        self::assertNotNull($this->revealAt($roundPuzzleId));
        // Still hidden on the rest of the site - the other round holds it
        self::assertNotNull($this->connection()->fetchOne('SELECT hide_until FROM puzzle WHERE id = :id AND hide_until > ' . TestClock::SQL_NOW, ['id' => CompetitionApiFixture::PUZZLE_HIDDEN_ENTIRELY]));
    }

    public function testAStartWithoutRevealStartsAndRevealsNothing(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $this->asPat(self::ORGANISER);

        $this->postJson($this->stopwatchUrl('start'), []);

        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame('started', $body['outcome']);
        self::assertIsArray($body['round']);
        self::assertIsArray($body['round']['stopwatch']);
        self::assertSame('running', $body['round']['stopwatch']['status']);
        self::assertSame([$roundPuzzleId], $body['round']['reveals_on_stopwatch_start']);
        self::assertNull($this->revealAt($roundPuzzleId));
        self::assertSame('running', $this->stopwatchStatus());

        // Only the public stopwatch topic - no reveal push, nothing of the puzzles
        $updates = self::hub()->getPublishedUpdates();
        self::assertCount(1, $updates);
        self::assertSame(['/round-stopwatch/' . self::ROUND], $updates[0]->getTopics());
        self::assertStringNotContainsString(self::SECRET_NAME, $updates[0]->getData());
    }

    public function testAStartWithRevealNeedsExactlyTheListThatWaits(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $this->asPat(self::ORGANISER);

        // Without a list, or a list without the tick: refused, never ignored
        $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->postJson($this->stopwatchUrl('start'), ['expected_round_puzzle_ids' => [$roundPuzzleId]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true, 'expected_round_puzzle_ids' => [$roundPuzzleId, strtoupper($roundPuzzleId)]]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // Another list - a puzzle more, one missing, an unknown one
        foreach ([[$roundPuzzleId, $this->fixtureSecretRoundPuzzleId()], [Uuid::uuid7()->toString()]] as $expected) {
            $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true, 'expected_round_puzzle_ids' => $expected]);
            self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            self::assertSame('/errors/reveal_changed_meanwhile', $this->json()['type']);
        }

        self::assertNull($this->revealAt($roundPuzzleId));
        self::assertNull($this->stopwatchStatus());
        self::assertCount(0, self::hub()->getPublishedUpdates());

        $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true, 'expected_round_puzzle_ids' => [strtoupper($roundPuzzleId)]]);

        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame('started', $body['outcome']);
        self::assertIsArray($body['round']);
        self::assertSame([], $body['round']['reveals_on_stopwatch_start']);
        self::assertFalse($this->puzzle($body['round'], $roundPuzzleId)['hidden']);
        self::assertNotNull($this->revealAt($roundPuzzleId));
        // The fixture's automatic secret puzzle stays hidden
        self::assertNull($this->revealAt($this->fixtureSecretRoundPuzzleId()));

        // The stopwatch topic, then the reveal push
        $updates = self::hub()->getPublishedUpdates();
        self::assertCount(2, $updates);
        self::assertSame(['/round-stopwatch/' . self::ROUND], $updates[0]->getTopics());
        self::assertSame([OfficialResultsLiveUpdates::topic(self::ROUND), OfficialResultsLiveUpdates::refereesTopic(self::ROUND)], $updates[1]->getTopics());
    }

    public function testARepeatedStartChangesNothing(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $this->asPat(self::ORGANISER);

        $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true, 'expected_round_puzzle_ids' => [$roundPuzzleId]]);
        self::assertResponseIsSuccessful();
        $startedAt = $this->connection()->fetchOne('SELECT stopwatch_started_at FROM competition_round WHERE id = :id', ['id' => self::ROUND]);
        $revealAt = $this->revealAt($roundPuzzleId);

        // The same request again (a retry) and a plain start: nothing moves
        foreach ([['reveal_puzzles' => true, 'expected_round_puzzle_ids' => [$roundPuzzleId]], []] as $body) {
            $this->postJson($this->stopwatchUrl('start'), $body);
            self::assertResponseIsSuccessful();
            self::assertSame('already_running', $this->json()['outcome']);
            self::assertSame($startedAt, $this->connection()->fetchOne('SELECT stopwatch_started_at FROM competition_round WHERE id = :id', ['id' => self::ROUND]));
            self::assertSame($revealAt, $this->revealAt($roundPuzzleId));
        }
    }

    public function testRevealWithNothingWaitingIsRefused(): void
    {
        $this->asPat(self::ORGANISER);

        $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true, 'expected_round_puzzle_ids' => [Uuid::uuid7()->toString()]]);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/errors/reveal_changed_meanwhile', $this->json()['type']);
        $detail = $this->json()['detail'];
        self::assertIsString($detail);
        self::assertStringContainsString('nothing waits for the stopwatch start', $detail);
        self::assertNull($this->stopwatchStatus());
    }

    public function testAScheduledStartWithRevealRevealsAtItsMomentAndCancelTakesItBack(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $this->asPat(self::ORGANISER);

        // A time without its offset is a guess - refused
        $this->postJson($this->stopwatchUrl('schedule'), ['starts_at' => '2030-01-01T10:00:00']);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->postJson($this->stopwatchUrl('schedule'), ['starts_at' => '2030-01-01T10:00:00Z', 'countdown_seconds' => 10]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->postJson($this->stopwatchUrl('schedule'), ['countdown_seconds' => 60, 'reveal_puzzles' => true, 'expected_round_puzzle_ids' => [$roundPuzzleId]]);

        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame('scheduled', $body['outcome']);
        self::assertIsArray($body['round']);
        self::assertIsArray($body['round']['stopwatch']);
        self::assertSame('scheduled', $body['round']['stopwatch']['status']);
        $puzzle = $this->puzzle($body['round'], $roundPuzzleId);
        // Still hidden until the moment, which it now waits for
        self::assertTrue($puzzle['hidden']);
        self::assertNotNull($puzzle['reveals_at']);
        self::assertNotNull($this->revealAt($roundPuzzleId));

        // "Start" while a countdown runs: refused by the stopwatch itself
        $this->postJson($this->stopwatchUrl('start'), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/errors/start_scheduled', $this->json()['type']);

        $this->postJson($this->stopwatchUrl('cancel'), []);
        self::assertResponseIsSuccessful();
        self::assertSame('cancelled', $this->json()['outcome']);
        // The reveal ahead is taken back
        self::assertNull($this->revealAt($roundPuzzleId));
    }

    public function testStopAndResetNeedTheConfirmation(): void
    {
        $this->asPat(self::ORGANISER);
        $this->postJson($this->stopwatchUrl('start'), []);
        self::assertResponseIsSuccessful();

        $this->postJson($this->stopwatchUrl('stop'), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('/errors/confirmation_required', $this->json()['type']);
        self::assertSame('running', $this->stopwatchStatus());

        $this->postJson($this->stopwatchUrl('stop'), ['confirm' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame('stopped', $this->json()['outcome']);
        self::assertSame('stopped', $this->stopwatchStatus());

        $this->postJson($this->stopwatchUrl('reset'), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        self::assertSame('stopped', $this->stopwatchStatus());

        $this->postJson($this->stopwatchUrl('reset'), ['confirm' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame('reset', $this->json()['outcome']);
        self::assertNull($this->stopwatchStatus());
    }

    public function testAStopOfAStopwatchThatNeverRanSaysUnchanged(): void
    {
        $this->asPat(self::ORGANISER);

        $this->postJson($this->stopwatchUrl('stop'), ['confirm' => true]);

        self::assertResponseIsSuccessful();
        self::assertSame('unchanged', $this->json()['outcome']);
        self::assertNull($this->stopwatchStatus());
    }

    public function testEveryAnswerIsPrivateNoStoreTheActionsAndErrorsToo(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $this->asPat(self::ORGANISER);

        $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true, 'expected_round_puzzle_ids' => [$roundPuzzleId]]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::SECRET_NAME, $this->content());
        $this->assertNoStore();

        $this->postJson($this->revealUrl($roundPuzzleId), []);
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->assertNoStore();
    }

    public function testMalformedExpectedIdsAreAClientErrorNeverA500(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $this->asPat(self::ORGANISER);

        foreach ([[['x']], [5], 'abc', [null]] as $expected) {
            $this->postJson($this->stopwatchUrl('start'), ['reveal_puzzles' => true, 'expected_round_puzzle_ids' => $expected]);
            $status = $this->browser->getResponse()->getStatusCode();
            self::assertTrue($status >= 400 && $status < 500, 'Got ' . $status . ' for ' . json_encode($expected));
        }

        self::assertNull($this->revealAt($roundPuzzleId));
        self::assertNull($this->stopwatchStatus());
    }

    public function testTheOperationsAreCountedByUriTemplate(): void
    {
        $this->asPat(self::ORGANISER);

        $this->browser->request('GET', $this->roundsUrl());
        $this->postJson($this->stopwatchUrl('start'), []);

        // Test-only service (config/services_test.php)
        $counter = $this->browser->getContainer()->get(InMemoryApiUsageCounter::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(InMemoryApiUsageCounter::class, $counter);
        $operations = array_map(static fn ($record): string => $record->operation, $counter->records());
        self::assertContains('GET /api/v1/competitions/{competitionId}/manage/rounds', $operations);
        self::assertContains('POST /api/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/start', $operations);
    }

    public function testTheOpenApiDocumentDescribesTheOperationsAndTheScope(): void
    {
        $document = $this->openApiDocument($this->browser);
        self::assertIsArray($document['paths']);

        foreach (['/api/v1/competitions/{competitionId}/manage/rounds' => 'get', '/api/v1/competitions/{competitionId}/manage/round-puzzles/{roundPuzzleId}/reveal' => 'post'] + array_fill_keys(array_map(static fn (string $action): string => '/api/v1/competitions/{competitionId}/manage/rounds/{roundId}/stopwatch/' . $action, ['start', 'schedule', 'cancel', 'stop', 'reset']), 'post') as $path => $method) {
            self::assertArrayHasKey($path, $document['paths'], $path);
            self::assertIsArray($document['paths'][$path]);
            self::assertArrayHasKey($method, $document['paths'][$path], $path);
        }

        self::assertStringContainsString('competitions:write', (string) json_encode($document['components'] ?? []));
        self::assertStringContainsString('expected_round_puzzle_ids', (string) json_encode($document['components'] ?? []));
    }

    private function roundsUrl(): string
    {
        return '/api/v1/competitions/' . self::COMPETITION . '/manage/rounds';
    }

    private function revealUrl(string $roundPuzzleId): string
    {
        return '/api/v1/competitions/' . self::COMPETITION . '/manage/round-puzzles/' . $roundPuzzleId . '/reveal';
    }

    private function stopwatchUrl(string $action): string
    {
        return '/api/v1/competitions/' . self::COMPETITION . '/manage/rounds/' . self::ROUND . '/stopwatch/' . $action;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postJson(string $url, array $body): void
    {
        self::hub()->reset();
        $this->browser->request('POST', $url, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: (string) json_encode((object) $body));
    }

    private function assertNoStore(): void
    {
        $cacheControl = (string) $this->browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
    }

    private function content(): string
    {
        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode($this->content(), true);
        self::assertIsArray($decoded, $this->content());
        /** @var array<string, mixed> $decoded */

        return $decoded;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function round(array $body, string $roundId): array
    {
        self::assertIsArray($body['rounds']);

        foreach ($body['rounds'] as $round) {
            self::assertIsArray($round);

            if ($round['id'] === $roundId) {
                /** @var array<string, mixed> $round */
                return $round;
            }
        }

        self::fail('No round ' . $roundId);
    }

    /**
     * @param array<mixed> $round
     * @return list<array<string, mixed>>
     */
    private function puzzles(array $round): array
    {
        self::assertIsArray($round['puzzles']);
        $puzzles = [];

        foreach ($round['puzzles'] as $puzzle) {
            self::assertIsArray($puzzle);
            /** @var array<string, mixed> $puzzle */
            $puzzles[] = $puzzle;
        }

        return $puzzles;
    }

    /**
     * @param array<mixed> $round
     * @return array<string, mixed>
     */
    private function puzzle(array $round, string $roundPuzzleId): array
    {
        foreach ($this->puzzles($round) as $puzzle) {
            if ($puzzle['round_puzzle_id'] === $roundPuzzleId) {
                return $puzzle;
            }
        }

        self::fail('No round puzzle ' . $roundPuzzleId);
    }

    /**
     * A new secret puzzle of ROUND_FUTURE waiting for the stopwatch start
     */
    private function stopwatchSecret(): string
    {
        $roundPuzzleId = Uuid::uuid7();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: self::ROUND,
            userId: self::ORGANISER,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: self::SECRET_NAME,
            piecesCount: 1000,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            shownAutomaticRevealAt: self::automaticRevealOf(self::ROUND),
        ));
        $bus->dispatch(new ChangeRoundPuzzleReveal($roundPuzzleId->toString(), PuzzleHideMode::Entirely, RoundPuzzleReveal::Stopwatch));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $roundPuzzleId->toString();
    }

    private function fixtureSecretRoundPuzzleId(): string
    {
        $id = $this->connection()->fetchOne(
            'SELECT id FROM competition_round_puzzle WHERE round_id = :round AND puzzle_id = :puzzle',
            ['round' => self::ROUND, 'puzzle' => CompetitionApiFixture::PUZZLE_HIDDEN_ENTIRELY],
        );
        self::assertIsString($id);

        return $id;
    }

    /**
     * A later round of the event keeps the puzzle secret on the whole site, past ROUND_FUTURE's reveal
     */
    private function anotherRoundHolds(string $puzzleId): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, self::COMPETITION);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($competition);
        self::assertNotNull($puzzle);

        $laterStart = new DateTimeImmutable(self::automaticRevealOf(self::ROUND)->modify('+10 days')->format('Y-m-d H:i:s'));
        $later = new CompetitionRound(id: Uuid::uuid7(), competition: $competition, name: 'Later Round', minutesLimit: 60, startsAt: $laterStart);
        $entityManager->persist($later);
        $entityManager->persist(new CompetitionRoundPuzzle(
            id: Uuid::uuid7(),
            round: $later,
            puzzle: $puzzle,
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            hidesEverywhere: true,
        ));
        $entityManager->flush();
        $entityManager->clear();

        $this->connection()->executeStatement(
            'UPDATE puzzle SET hide_until = :until, hide_image_until = :until WHERE id = :id',
            ['until' => $laterStart->modify('+1 hour')->format('Y-m-d H:i:s'), 'id' => $puzzleId],
        );
    }

    private function addMaintainer(string $playerId, string $competitionId): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, $competitionId);
        $player = $entityManager->find(Player::class, $playerId);
        self::assertNotNull($competition);
        self::assertNotNull($player);

        if ($competition->maintainers->contains($player) === false) {
            $competition->maintainers->add($player);
        }

        $entityManager->flush();
        $entityManager->clear();
    }

    private function revealAt(string $roundPuzzleId): null|string
    {
        $revealAt = $this->connection()->fetchOne('SELECT reveal_at FROM competition_round_puzzle WHERE id = :id', ['id' => $roundPuzzleId]);

        return is_string($revealAt) ? $revealAt : null;
    }

    private function stopwatchStatus(): null|string
    {
        $status = $this->connection()->fetchOne('SELECT stopwatch_status FROM competition_round WHERE id = :id', ['id' => self::ROUND]);

        return is_string($status) ? $status : null;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function asPat(string $playerId): void
    {
        PatTestHelper::addBearerToken($this->browser, PatTestHelper::createToken($this->browser, $playerId));
    }

    /**
     * @param list<non-empty-string> $scopes
     */
    private function asOAuth2(string $playerId, array $scopes): void
    {
        OAuth2TestHelper::addBearerToken($this->browser, OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::WRITE_CLIENT_ID, $playerId, $scopes));
    }

    private static function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }
}
