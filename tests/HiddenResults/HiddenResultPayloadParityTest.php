<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\MessageHandler\ReleaseHiddenResultHandler;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Value\FirstTryResolution;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenResultPhoto;
use SpeedPuzzling\Web\Value\SolvingTimeSource;

/**
 * The release must be exactly the normal add (docs/features/hidden-results.md §15): every field of the three add
 * messages is either carried by the stored payload or given at the release for a stated reason. A field added to an
 * add message fails here until the payload carries it (and its VERSION is thought about).
 */
final class HiddenResultPayloadParityTest extends TestCase
{
    private const string ID = '018d0099-0000-7000-8000-000000000001';
    private const string PUZZLE = '018d0003-0000-0000-0000-000000000001';

    /**
     * Fields the release gives itself, never stored in the payload
     */
    private const array GIVEN_AT_RELEASE = [
        'timeId' => 'the row id = the form\'s time_id',
        'trackingId' => 'the row id = the form\'s time_id',
        'userId' => 'the tracker of the row',
        'puzzleId' => 'the row\'s puzzle column (follows a merge)',
        'finishedPuzzlesPhoto' => 'restored from the private copy (payload cover)',
        'finishedPuzzlesPhotoBrowserMetadata' => 'the private copy\'s metadata (payload cover)',
        'stopwatchId' => 'the stopwatch was finished at the save, never again',
    ];

    /**
     * Add-message field => payload property, where the names differ
     */
    private const array RENAMED = [
        'totalTime' => 'time',
    ];

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function addMessages(): iterable
    {
        yield 'finished' => [AddPuzzleSolvingTime::class];
        yield 'unfinished' => [AddUnfinishedPuzzleSolvingTime::class];
        yield 'relax' => [AddPuzzleTracking::class];
    }

    /**
     * @param class-string $messageClass
     */
    #[DataProvider('addMessages')]
    public function testEveryFieldOfTheAddIsCarriedOrGivenAtTheRelease(string $messageClass): void
    {
        $payloadProperties = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionMethod(HiddenResultPayload::class, '__construct'))->getParameters(),
        );

        foreach ((new \ReflectionMethod($messageClass, '__construct'))->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (array_key_exists($name, self::GIVEN_AT_RELEASE)) {
                continue;
            }

            self::assertContains(
                self::RENAMED[$name] ?? $name,
                $payloadProperties,
                sprintf('%s::$%s is neither in HiddenResultPayload nor given at the release - a released result would lose it.', $messageClass, $name),
            );
        }
    }

    public function testTheStoredFormRoundTrips(): void
    {
        $payload = new HiddenResultPayload(
            kind: HiddenResultKind::Unfinished,
            time: '1:10:05',
            comment: 'With a "quote" and ünïcode',
            groupPlayers: ['#ABC123', 'A guest'],
            finishedAt: new DateTimeImmutable('2026-10-12 00:00:00'),
            firstAttempt: true,
            unboxed: true,
            teamName: 'The Corners',
            competitionId: '018d0002-0000-0000-0000-000000000001',
            seriesId: null,
            roundId: '018d0005-0000-0000-0000-000000000001',
            firstTryResolution: FirstTryResolution::None,
            createdVia: SolvingTimeSource::Form,
            duplicateConfirmed: true,
            paceConfirmedExpectedSeconds: 3600,
            piecesPlaced: 479,
            timeLimitMinutes: 60,
            cover: new HiddenResultPhoto('private/hidden-results/p/i/0.jpg', 'finished.jpg', 'image/jpeg', null),
            photoRefs: [HiddenResultPayload::REF_COVER, HiddenResultPayload::REF_PHOTO_PREFIX . '0'],
            photos: [new HiddenResultPhoto('private/hidden-results/p/i/1.jpg', 'second.jpg', 'image/jpeg', null)],
            photosPublic: true,
            customValues: ['field-id' => 'Kept'],
        );

        $stored = json_decode((string) json_encode($payload->toArray()), true);
        self::assertIsArray($stored);
        $back = HiddenResultPayload::fromArray($stored);

        self::assertEquals($payload, $back);
        self::assertSame(HiddenResultPayload::VERSION, $stored['v']);
        self::assertSame(['private/hidden-results/p/i/0.jpg', 'private/hidden-results/p/i/1.jpg'], $back->storedPaths());
    }

    /**
     * API v1 keeps the add message it would have dispatched (HiddenResultPayload::fromAddMessage()): the release must
     * dispatch exactly that message again - every field, whatever its value, except those given at the release.
     *
     * @return iterable<string, array{AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime}>
     */
    public static function apiAddMessages(): iterable
    {
        $finishedAt = new DateTimeImmutable('2026-10-12T00:00:00+00:00');

        yield 'finished, every field set' => [new AddPuzzleSolvingTime(
            timeId: Uuid::fromString(self::ID),
            userId: 'auth0|someone',
            puzzleId: self::PUZZLE,
            competitionId: '018d0002-0000-0000-0000-000000000001',
            time: '41:13',
            comment: 'Testing the event puzzle',
            finishedPuzzlesPhoto: null,
            groupPlayers: ['#ABC123', 'A guest'],
            finishedAt: $finishedAt,
            firstAttempt: true,
            unboxed: true,
            roundId: '018d0005-0000-0000-0000-000000000001',
            teamName: 'The Corners',
            firstTryResolution: FirstTryResolution::MoveHere,
            createdVia: SolvingTimeSource::Api,
            duplicateConfirmed: true,
            paceConfirmedExpectedSeconds: 2400,
            seriesId: '018d0006-0000-0000-0000-000000000001',
        )];

        yield 'finished, as the API sends it' => [new AddPuzzleSolvingTime(
            timeId: Uuid::fromString(self::ID),
            userId: 'auth0|someone',
            puzzleId: self::PUZZLE,
            competitionId: null,
            time: '1:02:03',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
            createdVia: SolvingTimeSource::Api,
        )];

        yield 'unfinished, every field set' => [new AddUnfinishedPuzzleSolvingTime(
            timeId: Uuid::fromString(self::ID),
            userId: 'auth0|someone',
            puzzleId: self::PUZZLE,
            competitionId: '018d0002-0000-0000-0000-000000000001',
            piecesPlaced: 479,
            totalTime: '1:10:05',
            comment: 'Ran out of time',
            finishedPuzzlesPhoto: null,
            groupPlayers: ['#ABC123'],
            finishedAt: $finishedAt,
            firstAttempt: true,
            unboxed: true,
            roundId: '018d0005-0000-0000-0000-000000000001',
            teamName: 'The Corners',
            firstTryResolution: FirstTryResolution::MoveHere,
            createdVia: SolvingTimeSource::Api,
            seriesId: '018d0006-0000-0000-0000-000000000001',
            timeLimitMinutes: 60,
        )];

        yield 'unfinished, stopped at the limit' => [new AddUnfinishedPuzzleSolvingTime(
            timeId: Uuid::fromString(self::ID),
            userId: 'auth0|someone',
            puzzleId: self::PUZZLE,
            competitionId: null,
            piecesPlaced: 300,
            totalTime: null,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
            roundId: '018d0005-0000-0000-0000-000000000001',
            createdVia: SolvingTimeSource::Api,
        )];
    }

    #[DataProvider('apiAddMessages')]
    public function testTheApisAddMessageIsReleasedAsItWas(AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime $message): void
    {
        // Stored and read back, as the row keeps it for weeks
        $stored = json_decode((string) json_encode(HiddenResultPayload::fromAddMessage($message)->toArray()), true);
        self::assertIsArray($stored);

        $released = ReleaseHiddenResultHandler::addMessage(self::ID, $message->userId, $message->puzzleId, HiddenResultPayload::fromArray($stored), null);

        self::assertEquals($message, $released);
    }

    /**
     * The form and the API keep the same payload for the same result: the form's own fields (the photo row, "Show to
     * others", custom values) aside, a payload the API builds is one the form could have built.
     */
    public function testTheApiFillsTheSameFieldsTheFormFills(): void
    {
        $payload = HiddenResultPayload::fromAddMessage(new AddPuzzleSolvingTime(
            timeId: Uuid::fromString(self::ID),
            userId: 'auth0|someone',
            puzzleId: self::PUZZLE,
            competitionId: null,
            time: '41:13',
            comment: 'Same result',
            finishedPuzzlesPhoto: null,
            groupPlayers: ['#ABC123'],
            finishedAt: new DateTimeImmutable('2026-10-12T00:00:00+00:00'),
            firstAttempt: true,
            unboxed: false,
            createdVia: SolvingTimeSource::Api,
        ))->toArray();

        self::assertSame(HiddenResultKind::Finished->value, $payload['kind']);
        self::assertSame(SolvingTimeSource::Api->value, $payload['created_via']);
        self::assertNull($payload['photo_refs']);
        self::assertNull($payload['photos_public']);
        self::assertNull($payload['cover']);
        self::assertSame([], $payload['photos']);
        self::assertEquals(new \stdClass(), $payload['custom_values']);
        self::assertSame(array_keys((new HiddenResultPayload(HiddenResultKind::Finished, null, null, [], null))->toArray()), array_keys($payload));
    }

    public function testAnUnknownVersionIsNeverGuessed(): void
    {
        $this->expectException(\Throwable::class);

        HiddenResultPayload::fromArray(['v' => HiddenResultPayload::VERSION + 1, 'kind' => 'finished']);
    }
}
