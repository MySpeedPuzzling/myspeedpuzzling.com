<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Api\V1;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use SpeedPuzzling\Web\Tests\OpenApiAssertions;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * API v1 "don't show this result yet" (docs/features/hidden-results.md §4): hidden_until / hidden_until_round_id on
 * POST /me/solving-times, and GET / PATCH / DELETE /me/hidden-results. The suite's clock: 2026-10-14 12:00 UTC.
 */
final class HiddenResultsApiTest extends WebTestCase
{
    use OpenApiAssertions;
    use OverridesFeatureFlagEnv;

    private const string CREATE = '/api/v1/me/solving-times';
    private const string LIST = '/api/v1/me/hidden-results';
    // 10:00 in Prague (CEST) two days after the suite's clock
    private const string IN_TWO_DAYS = '2026-10-16T10:00:00+02:00';
    private const string IN_TWO_DAYS_UTC = '2026-10-16T08:00:00+00:00';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testWithAnOffsetItIsSavedHiddenAndIsNoResult(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        $body = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'comment' => 'Testing the event puzzle', 'finished_at' => '2026-10-12', 'hidden_until' => self::IN_TWO_DAYS]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $id = self::string($body['time_id']);
        self::assertSame(self::IN_TWO_DAYS_UTC, $body['hidden_until']);
        // A set time has no round
        self::assertArrayHasKey('hidden_until_round_id', $body);
        self::assertNull($body['hidden_until_round_id']);
        self::assertSame(2473, $body['time_seconds']);
        self::assertSame('2026-10-12T00:00:00+00:00', $body['finished_at']);
        self::assertSame('Testing the event puzzle', $body['comment']);
        self::assertNull($body['prediction']);

        self::assertFalse($this->resultExists($id));
        /** @var array{player_id: string, puzzle_id: string, release_at: string, timezone: string, payload: string} $row */
        $row = $this->database()->fetchAssociative('SELECT player_id, puzzle_id, release_at, timezone, payload FROM hidden_result WHERE id = :id', ['id' => $id]);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $row['player_id']);
        self::assertSame('2026-10-16 08:00:00', $row['release_at']);
        // An offset is no zone: the owner's own zone, else UTC (this player has none)
        self::assertSame('UTC', $row['timezone']);
        $payload = json_decode($row['payload'], true);
        self::assertIsArray($payload);
        self::assertSame('api', $payload['created_via']);
        self::assertSame('41:13', $payload['time']);

        // Not in "my results", not in the lookup
        self::assertStringNotContainsString($id, $this->get('/api/v1/me/results'));
        $this->request('POST', '/api/v1/me/solving-times/lookup', ['time_ids' => [$id]]);
        self::assertResponseIsSuccessful();
        $lookup = $this->json();
        self::assertSame([$id], $lookup['missing']);
    }

    public function testTheOwnersOwnZoneShowsTheMoment(): void
    {
        $this->asPat(PlayerFixture::PLAYER_WITH_STRIPE);

        $body = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hidden_until' => '2026-10-16T08:00:00Z']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('Europe/London', $this->database()->fetchOne('SELECT timezone FROM hidden_result WHERE id = :id', ['id' => $body['time_id']]));
    }

    public function testTheMomentIsRefusedWithoutAnOffsetInThePastOrTooFarAhead(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        foreach (
            [
            'no offset' => '2026-10-16T10:00:00',
            'a day only' => '2026-10-16',
            'no such day' => '2026-02-30T10:00:00+01:00',
            'not a date' => 'whenever it suits',
            'in the past' => '2026-10-14T11:00:00Z',
            'under a minute ahead' => '2026-10-14T12:00:30Z',
            'over 90 days ahead' => '2027-01-13T12:00:00Z',
            ] as $case => $hiddenUntil
        ) {
            $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hidden_until' => $hiddenUntil]);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertSame(['hidden_until'], $this->violationPaths(), $case);
        }

        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(0, $this->resultCount(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 2473));
    }

    public function testBothAnchorsAreRefused(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hidden_until' => self::IN_TWO_DAYS, 'hidden_until_round_id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(0, $this->resultCount(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 2473));
    }

    public function testAnUpcomingRoundIsTheMoment(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        $body = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hidden_until_round_id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $body['hidden_until_round_id']);
        self::assertSame(
            CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION,
            $this->database()->fetchOne('SELECT release_round_id FROM hidden_result WHERE id = :id', ['id' => $body['time_id']]),
        );

        foreach (['malformed' => 'not-a-round', 'unknown' => '018d0005-0000-0000-0000-0000000000ff'] as $case => $roundId) {
            $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'time' => '41:13', 'hidden_until_round_id' => $roundId]);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
            self::assertSame(['hidden_until_round_id'], $this->violationPaths(), $case);
        }

        self::assertSame(1, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
    }

    public function testTheDocsSpellingIsHonouredNeverSavedShown(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        // docs/features/hidden-results.md wrote the fields in camelCase - the wire is snake_case, both must hide it
        $body = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hiddenUntil' => self::IN_TWO_DAYS]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(self::IN_TWO_DAYS_UTC, $body['hidden_until']);
        self::assertFalse($this->resultExists(self::string($body['time_id'])));
    }

    public function testTheDocsSpellingOfTheRoundIsHonouredToo(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        $body = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hiddenUntilRoundId' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $body['hidden_until_round_id']);
        self::assertFalse($this->resultExists(self::string($body['time_id'])));
    }

    public function testAMisspelledHideFieldIsRefusedNeverPublished(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        // The serializer drops unknown keys - without the guard each of these would publish the result at once
        foreach (['hidden_unil', 'Hidden_Until', 'hiddenuntil', 'hide_until', 'hidden-until', 'hidden_until_round'] as $key) {
            $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', $key => self::IN_TWO_DAYS]);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $key);
            self::assertStringContainsString($key, (string) $this->browser->getResponse()->getContent(), $key);
        }

        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(0, $this->resultCount(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 2473));
    }

    public function testWithoutADayItIsDatedTheDayItWasSavedNotTheRelease(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        // The suite's clock is two days before IN_TWO_DAYS; this player has no zone = UTC
        $body = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hidden_until' => self::IN_TWO_DAYS]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('2026-10-14T00:00:00+00:00', $body['finished_at']);
        $payload = json_decode(self::string($this->database()->fetchOne('SELECT payload FROM hidden_result WHERE id = :id', ['id' => $body['time_id']])), true);
        self::assertIsArray($payload);
        self::assertSame('2026-10-14T00:00:00+00:00', $payload['finished_at']);
    }

    public function testSwitchedOffTheFieldsAreRefusedAndNothingIsSaved(): void
    {
        $this->overrideFeatureFlagEnv('HIDDEN_RESULTS', false);
        $this->browser = $this->restartedBrowser();
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        foreach (['hidden_until' => self::IN_TWO_DAYS, 'hidden_until_round_id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION] as $field => $value) {
            $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', $field => $value]);

            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $field);
            self::assertSame([$field], $this->violationPaths());
            self::assertStringContainsString('switched off', (string) $this->browser->getResponse()->getContent());
        }

        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(0, $this->resultCount(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 2473));

        // The list still answers (nothing waiting may get stuck)
        $this->get(self::LIST);
    }

    public function testAFirstTryAlreadyHeldIsRefusedBeforeAnythingIsSaved(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_1500_02, 'time' => '1:30:00', 'first_attempt' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_1500_02, 'time' => '1:20:00', 'first_attempt' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $shown = $this->problem();

        $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_1500_02, 'time' => '1:20:00', 'first_attempt' => true, 'hidden_until' => self::IN_TWO_DAYS]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        // The very answer of the shown result
        self::assertSame($shown, $this->problem());
        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * Every refusal of a result shown at once is the same refusal for a hidden one - status and violations - and
     * nothing is saved either way.
     */
    public function testTheRefusalsOfAShownResultAreTheSame(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        $cases = [
            'unknown puzzle' => ['puzzle_id' => '018d0003-0000-0000-0000-0000000000ff', 'time' => '41:13'],
            'malformed puzzle' => ['puzzle_id' => 'nope', 'time' => '41:13'],
            'a time too fast to be real' => ['puzzle_id' => PuzzleFixture::PUZZLE_1500_02, 'time' => '00:05'],
            'unfinished without an event' => ['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'pieces_placed' => 300],
            'unknown round' => ['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'round_id' => '018d0005-0000-0000-0000-0000000000ff'],
            'no time' => ['puzzle_id' => PuzzleFixture::PUZZLE_500_01],
        ];

        foreach ($cases as $case => $input) {
            $this->create($input);
            $shownStatus = $this->browser->getResponse()->getStatusCode();
            self::assertGreaterThanOrEqual(400, $shownStatus, $case);
            $shownPaths = $shownStatus === 422 ? $this->violationPaths() : [];

            $this->create([...$input, 'hidden_until' => self::IN_TWO_DAYS]);
            self::assertResponseStatusCodeSame($shownStatus, $case);
            self::assertSame($shownPaths, $shownStatus === 422 ? $this->violationPaths() : [], $case);
        }

        // A group of nobody but yourself: a violation on group_players (the shown save has no answer of its own for it)
        $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'group_players' => ['#' . $this->codeOf(PlayerFixture::PLAYER_REGULAR)], 'hidden_until' => self::IN_TWO_DAYS]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['group_players'], $this->violationPaths());

        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * Without the fields the create is the one it always was - not a key more in its answer.
     */
    public function testAShownResultIsAnsweredExactlyAsBefore(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);

        $body = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'finished_at' => '2026-10-12']);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame([
            'time_id', 'puzzle_id', 'time_seconds', 'finished_at', 'first_attempt', 'unboxed', 'comment', 'round_id',
            'competition_id', 'series_id', 'prediction', 'date_precision', 'pieces_placed', 'finished_later_seconds',
            'time_limit_seconds', 'estimated_finish_low_seconds', 'estimated_finish_high_seconds', 'kept_going_seconds',
        ], array_keys($body));
        self::assertTrue($this->resultExists(self::string($body['time_id'])));
        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
    }

    public function testIdempotencyKeys(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $input = ['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'finished_at' => '2026-10-12', 'hidden_until' => self::IN_TWO_DAYS];

        // A retry: the same answer, one row
        $first = $this->create($input, 'hidden-key-1');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $firstBody = (string) $this->browser->getResponse()->getContent();
        $this->create($input, 'hidden-key-1');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame($firstBody, (string) $this->browser->getResponse()->getContent());
        self::assertSame(1, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));

        // The key again for another result
        $this->create([...$input, 'time' => '45:00'], 'hidden-key-1');
        $this->assertKeyReused();

        // The key of a waiting result without hidden_until: another result - the waiting one is never published
        $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'finished_at' => '2026-10-12'], 'hidden-key-1');
        $this->assertKeyReused();
        self::assertFalse($this->resultExists(self::string($first['time_id'])));

        // The key of a shown result, now with hidden_until: the result as saved (no hidden_until - it is shown)
        $shown = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'time' => '50:00', 'finished_at' => '2026-10-12'], 'shown-key');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $again = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'time' => '50:00', 'finished_at' => '2026-10-12', 'hidden_until' => self::IN_TWO_DAYS], 'shown-key');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame($shown['time_id'], $again['time_id']);
        self::assertArrayNotHasKey('hidden_until', $again);
        self::assertSame(1, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));

        // ...and for another result
        $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'time' => '55:00', 'finished_at' => '2026-10-12', 'hidden_until' => self::IN_TWO_DAYS], 'shown-key');
        $this->assertKeyReused();
    }

    /**
     * A retry after the hidden first try was shown: answered as the result it became, not refused as a second first try.
     */
    public function testARetryAfterItWasShownIsAnsweredAsTheResult(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $input = ['puzzle_id' => PuzzleFixture::PUZZLE_1500_02, 'time' => '1:20:00', 'first_attempt' => true, 'hidden_until' => self::IN_TWO_DAYS];

        $created = $this->create($input, 'first-try-key');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->request('PATCH', self::LIST . '/' . self::string($created['time_id']), ['release_now' => true]);
        self::assertSame('released', $this->json()['status']);

        $retry = $this->create($input, 'first-try-key');
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame($created['time_id'], $retry['time_id']);
        self::assertTrue($retry['first_attempt']);
        self::assertArrayNotHasKey('hidden_until', $retry);
        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
    }

    public function testTheListScopesAndTheCoPuzzlersReadOnlyRow(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $own = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hidden_until' => self::IN_TWO_DAYS]);
        $pair = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'time' => '30:00', 'group_players' => ['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)], 'hidden_until_round_id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $list = $this->listOf();
        self::assertSame(2, $list['count']);
        $rows = $this->rowsById($list);
        $ownRow = $rows[self::string($own['time_id'])];
        self::assertTrue($ownRow['is_owner']);
        self::assertNull($ownRow['tracker_name']);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $ownRow['puzzle_id']);
        self::assertSame('finished', $ownRow['kind']);
        self::assertSame(2473, $ownRow['time_seconds']);
        self::assertSame(1, $ownRow['group_size']);
        self::assertSame(self::IN_TWO_DAYS_UTC, $ownRow['hidden_until']);
        self::assertSame('waiting', $ownRow['status']);
        self::assertNull($ownRow['failure']);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $rows[self::string($pair['time_id'])]['hidden_until_round_id']);
        // Never the tracker's id
        self::assertArrayNotHasKey('player_id', $ownRow);
        self::assertArrayNotHasKey('tracker_id', $ownRow);

        // The co-puzzler: read-only, named tracker, their own rows only
        $this->asPat(PlayerFixture::PLAYER_WITH_FAVORITES);
        $theirs = $this->listOf();
        self::assertSame(1, $theirs['count']);
        $row = $this->rowsById($theirs)[self::string($pair['time_id'])];
        self::assertFalse($row['is_owner']);
        self::assertIsString($row['tracker_name']);
        self::assertNotSame('', $row['tracker_name']);
        self::assertSame(2, $row['group_size']);

        // A stranger: nothing
        $this->asPat(PlayerFixture::PLAYER_ADMIN);
        self::assertSame(0, $this->listOf()['count']);

        // OAuth2: results:read or solving-times:write lists, profile:read alone does not
        foreach ([['results:read'], ['solving-times:write']] as $scopes) {
            $this->asOAuth2(PlayerFixture::PLAYER_REGULAR, $scopes);
            self::assertSame(2, $this->listOf()['count'], implode(',', $scopes));
        }

        $this->asOAuth2(PlayerFixture::PLAYER_REGULAR, ['profile:read']);
        $this->request('GET', self::LIST);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testChangeTheMoment(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $created = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'time' => '30:00', 'group_players' => ['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)], 'hidden_until' => self::IN_TWO_DAYS]);
        $url = self::LIST . '/' . self::string($created['time_id']);

        $this->request('PATCH', $url, ['hidden_until' => '2026-10-20T18:30:00+02:00']);
        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame('2026-10-20T16:30:00+00:00', $body['hidden_until']);
        self::assertSame('waiting', $body['status']);
        self::assertSame('2026-10-20 16:30:00', $this->database()->fetchOne('SELECT release_at FROM hidden_result WHERE id = :id', ['id' => $created['time_id']]));

        // merge-patch+json too, and a round
        $this->request('PATCH', $url, ['hidden_until_round_id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION], 'application/merge-patch+json');
        self::assertResponseIsSuccessful();
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $this->json()['hidden_until_round_id']);

        foreach (
            [
            'no offset' => ['hidden_until' => '2026-10-20T18:30:00'],
            'nothing' => [],
            'two changes' => ['hidden_until' => '2026-10-20T18:30:00+02:00', 'release_now' => true],
            ] as $case => $change
        ) {
            $this->request('PATCH', $url, $change);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, $case);
        }

        // Only its tracker: the co-puzzler and a stranger get a 404, a read-only token a 403
        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN] as $other) {
            $this->asPat($other);
            $this->request('PATCH', $url, ['hidden_until' => '2026-10-21T18:30:00+02:00']);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $other);
        }

        $this->asOAuth2(PlayerFixture::PLAYER_REGULAR, ['results:read']);
        $this->request('PATCH', $url, ['hidden_until' => '2026-10-21T18:30:00+02:00']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testReleaseNowMakesItAResultWithTheKnownId(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $created = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hidden_until' => self::IN_TWO_DAYS]);
        $id = self::string($created['time_id']);

        $this->asPat(PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->request('PATCH', self::LIST . '/' . $id, ['release_now' => true]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertFalse($this->resultExists($id));

        // The docs' camelCase spelling, as a merge patch
        $this->asOAuth2(PlayerFixture::PLAYER_REGULAR, ['solving-times:write']);
        $this->request('PATCH', self::LIST . '/' . $id, ['releaseNow' => true], 'application/merge-patch+json');
        self::assertResponseIsSuccessful();
        self::assertSame('released', $this->json()['status']);

        self::assertTrue($this->resultExists($id));
        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        self::assertStringContainsString($id, $this->get('/api/v1/me/results'));
        self::assertSame('api', $this->database()->fetchOne('SELECT created_via FROM puzzle_solving_time WHERE id = :id', ['id' => $id]));
    }

    public function testAtItsMomentItAppearsInMyResultsWithTheKnownId(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $created = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hidden_until' => self::IN_TWO_DAYS]);
        $id = self::string($created['time_id']);
        self::assertStringNotContainsString($id, $this->get('/api/v1/me/results'));

        $clock = self::getContainer()->get(ClockInterface::class);
        $clock->sleep(2 * 86400);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReleaseHiddenResult($id));

        self::assertStringContainsString($id, $this->get('/api/v1/me/results'));
        self::assertSame(0, $this->listOf()['count']);
        $this->request('POST', '/api/v1/me/solving-times/lookup', ['time_ids' => [$id]]);
        self::assertSame([], $this->json()['missing']);
    }

    public function testDeleteLeavesNoTombstone(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $created = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'time' => '30:00', 'group_players' => ['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)], 'hidden_until' => self::IN_TWO_DAYS]);
        $url = self::LIST . '/' . self::string($created['time_id']);

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN] as $other) {
            $this->asPat($other);
            $this->request('DELETE', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $other);
        }

        $this->asOAuth2(PlayerFixture::PLAYER_REGULAR, ['results:read']);
        $this->request('DELETE', $url);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame(1, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));

        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $this->request('DELETE', $url);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertSame(0, $this->hiddenCount(PlayerFixture::PLAYER_REGULAR));
        self::assertFalse($this->resultExists(self::string($created['time_id'])));
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*)::int FROM solving_time_tombstone WHERE solving_time_id = :id', ['id' => $created['time_id']]));
        self::assertStringNotContainsString(self::string($created['time_id']), $this->get('/api/v1/me/solving-times/deleted'));

        $this->request('DELETE', $url);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * A row created through the API is shown on the website like any other: its owner's block and Change time page.
     */
    public function testTheWebsiteShowsAnApiCreatedRow(): void
    {
        $this->asPat(PlayerFixture::PLAYER_REGULAR);
        $created = $this->create(['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '41:13', 'hidden_until' => self::IN_TWO_DAYS]);
        $id = self::string($created['time_id']);

        $this->browser->setServerParameter('HTTP_AUTHORIZATION', '');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#hidden-results [data-hidden-result-id="' . $id . '"]');

        $this->browser->request('GET', '/en/hidden-results/' . $id . '/change-time');
        self::assertResponseIsSuccessful();
        self::assertSame('2026-10-16T08:00', $this->browser->getCrawler()->filter('input[name="hidden_until[at]"]')->attr('value'));
    }

    public function testOpenApiDocumentsTheFields(): void
    {
        $document = $this->openApiDocument($this->browser);
        $json = (string) json_encode($document, JSON_UNESCAPED_SLASHES);

        foreach (['hidden_until', 'hidden_until_round_id', 'release_now', 'is_owner', '/api/v1/me/hidden-results', '/api/v1/me/hidden-results/{hiddenResultId}'] as $expected) {
            self::assertStringContainsString($expected, $json, $expected);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function create(array $input, null|string $idempotencyKey = null): array
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($idempotencyKey !== null) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $idempotencyKey;
        }

        $this->browser->request('POST', self::CREATE, server: $server, content: (string) json_encode($input));
        $decoded = json_decode((string) $this->browser->getResponse()->getContent(), true);
        /** @var array<string, mixed> $body */
        $body = is_array($decoded) ? $decoded : [];

        return $body;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function request(string $method, string $url, null|array $input = null, string $contentType = 'application/json'): void
    {
        $this->browser->request($method, $url, server: ['CONTENT_TYPE' => $contentType], content: $input !== null ? (string) json_encode($input) : null);
    }

    private function get(string $url): string
    {
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function listOf(): array
    {
        $this->get(self::LIST);

        return $this->json();
    }

    /**
     * @param array<string, mixed> $list
     * @return array<string, array<string, mixed>>
     */
    private function rowsById(array $list): array
    {
        $rows = [];
        self::assertIsArray($list['hidden_results']);

        foreach ($list['hidden_results'] as $row) {
            self::assertIsArray($row);
            /** @var array<string, mixed> $row */
            $rows[self::string($row['id'])] = $row;
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function violationPaths(): array
    {
        $body = $this->json();
        $paths = [];

        foreach (is_array($body['violations'] ?? null) ? $body['violations'] : [] as $violation) {
            self::assertIsArray($violation);
            $paths[] = self::string($violation['propertyPath']);
        }

        sort($paths);

        return $paths;
    }

    /**
     * A problem answer without the debug trace of the test environment
     *
     * @return array<string, mixed>
     */
    private function problem(): array
    {
        $body = $this->json();
        unset($body['trace']);

        return $body;
    }

    private function assertKeyReused(): void
    {
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('idempotency_key_reused', (string) $this->browser->getResponse()->getContent());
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

    private function restartedBrowser(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return self::createClient();
    }

    private function codeOf(string $playerId): string
    {
        return self::string($this->database()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function resultExists(string $id): bool
    {
        return $this->database()->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE id = :id', ['id' => $id]) !== false;
    }

    private function hiddenCount(string $playerId): int
    {
        $count = $this->database()->fetchOne('SELECT COUNT(*)::int FROM hidden_result WHERE player_id = :id', ['id' => $playerId]);
        self::assertIsInt($count);

        return $count;
    }

    private function resultCount(string $playerId, string $puzzleId, int $seconds): int
    {
        $count = $this->database()->fetchOne(
            'SELECT COUNT(*)::int FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle AND seconds_to_solve = :seconds',
            ['player' => $playerId, 'puzzle' => $puzzleId, 'seconds' => $seconds],
        );
        self::assertIsInt($count);

        return $count;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
