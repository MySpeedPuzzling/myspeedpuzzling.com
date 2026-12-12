<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CouldNotGenerateUniqueCode;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use Symfony\Contracts\Translation\TranslatorInterface;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Message\StoreResultPhotos;
use SpeedPuzzling\Web\Message\DeleteHiddenResultObjects;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\MessageHandler\ReleaseHiddenResultHandler;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\SolvingTimeGraveyardRepository;
use SpeedPuzzling\Web\Services\CustomFields\CustomValuesOfAddedResult;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultPhotoStorage;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosForm;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\HiddenResultReleaseOutcome;
use SpeedPuzzling\Web\Value\ResultPhotoRef;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * What a release must never do (docs/features/hidden-results.md §15 "Release - what"): show a result without a kept
 * photo that could not be read, park a refusal that may pass next time for good, add a result its owner deleted since,
 * or throw on a stored form it can not read. And the block never names a puzzle a competition keeps secret.
 */
final class HiddenResultReleaseSafetyTest extends KernelTestCase
{
    use HiddenResultScenario;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testAKeptPhotoThatCanNotBeReadKeepsItWaitingAndNothingIsDeleted(): void
    {
        $until = $this->inDays(1);
        $stashed = self::getContainer()->get(PhotoStash::class)->keep($this->jpeg(), PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($stashed);
        $id = $this->saveHidden(
            $until,
            cover: $this->jpeg(),
            photoRefs: [ResultPhotoRef::form()->toString(), ResultPhotoRef::upload($stashed->token)->toString()],
        );
        $payload = $this->jsonOf($id);
        self::assertIsArray($payload['cover']);
        self::assertIsArray($payload['photos']);
        self::assertIsArray($payload['photos'][0]);
        $cover = self::text($payload['cover']['path']);
        $second = self::text($payload['photos'][0]['path']);

        // Storage loses (or can not give back right now) the second photo
        $filesystem = self::getContainer()->get(Filesystem::class);
        $filesystem->delete($second);
        $this->asyncTransport()->reset();
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        self::assertSame(HiddenResultReleaseOutcome::StillWaiting, $this->release($id));
        self::assertSame('waiting', $this->hiddenRow($id)['status'] ?? null);
        self::assertNull($this->resultRow($id), 'Never shown without a photo it had.');
        self::assertTrue($filesystem->fileExists($cover), 'The cover stays for the next try.');
        self::assertSame([], array_filter(
            $this->asyncTransport()->getSent(),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof DeleteHiddenResultObjects,
        ));
    }

    public function testPhotosThePhotoRowCouldNotSaveKeepTheirCopies(): void
    {
        $until = $this->inDays(1);
        $stashed = self::getContainer()->get(PhotoStash::class)->keep($this->jpeg(), PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($stashed);
        $id = $this->saveHidden(
            $until,
            cover: $this->jpeg(),
            photoRefs: [ResultPhotoRef::form()->toString(), ResultPhotoRef::upload($stashed->token)->toString()],
        );
        $payload = $this->jsonOf($id);
        self::assertIsArray($payload['cover']);
        self::assertIsArray($payload['photos']);
        self::assertIsArray($payload['photos'][0]);
        $cover = self::text($payload['cover']['path']);
        $second = self::text($payload['photos'][0]['path']);
        $this->asyncTransport()->reset();
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        // Saving photos 2-5 breaks (storage, a bug) after the result is added
        $outcome = $this->handlerWith(StoreResultPhotos::class, new \RuntimeException('Storage hiccup'))(new ReleaseHiddenResult($id));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

        self::assertSame(HiddenResultReleaseOutcome::Released, $outcome);
        self::assertNotNull($this->resultRow($id), 'The result is shown.');
        $deleted = [];

        foreach ($this->asyncTransport()->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof DeleteHiddenResultObjects) {
                $deleted = [...$deleted, ...$message->paths];
            }
        }

        self::assertSame([$cover], $deleted, 'Only the cover the add took is deleted - the second photo\'s copy stays.');
        self::assertNotContains($second, $deleted);
    }

    public function testARowWithAStoredFormThatCanNotBeReadNeverBlocksTheFormAndCanBeDeleted(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['firstAttempt' => true]);
        $this->db()->executeStatement("UPDATE hidden_result SET payload = jsonb_set(payload, '{v}', '99') WHERE id = :id", ['id' => $id]);

        // The next hidden result (also a first try of another puzzle) is still accepted
        $next = $this->saveHidden(puzzleId: PuzzleFixture::PUZZLE_1000_04, payloadOverrides: ['firstAttempt' => true]);
        self::assertNotNull($this->hiddenRow($next));

        // The owner's block still shows it
        self::assertNotSame([], array_filter(
            self::getContainer()->get(GetHiddenResults::class)->forPlayer(PlayerFixture::PLAYER_REGULAR),
            static fn ($row): bool => $row->id === $id,
        ));

        $this->bus()->dispatch(new DeleteHiddenResult($id, PlayerFixture::PLAYER_REGULAR));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

        self::assertNull($this->hiddenRow($id));
    }

    /**
     * @return iterable<string, array{class-string<\Throwable>, HiddenResultReleaseOutcome, null|string}>
     */
    public static function refusals(): iterable
    {
        yield 'too fast: the same submit is refused again' => [SuspiciousPpm::class, HiddenResultReleaseOutcome::NeedsAttention, 'refused'];
        yield 'a first try saved meanwhile' => [FirstTryAlreadyTaken::class, HiddenResultReleaseOutcome::NeedsAttention, 'first_try_taken'];
        yield 'one of ours that may pass next time' => [CouldNotGenerateUniqueCode::class, HiddenResultReleaseOutcome::StillWaiting, null];
        yield 'one of ours not known to be final' => [StopwatchNotFound::class, HiddenResultReleaseOutcome::StillWaiting, null];
        yield 'not ours (database, storage)' => [\RuntimeException::class, HiddenResultReleaseOutcome::StillWaiting, null];
        // Made secret between the release's own reveal check and the add (docs/features/hidden-results.md §8)
        yield 'the puzzle went secret just now' => [PuzzleNotRevealedYet::class, HiddenResultReleaseOutcome::WaitingForReveal, null];
    }

    /**
     * @param class-string<\Throwable> $exceptionClass
     */
    #[DataProvider('refusals')]
    public function testOnlyAKnownFinalRefusalWaitsForTheOwner(string $exceptionClass, HiddenResultReleaseOutcome $expected, null|string $failure): void
    {
        $until = $this->inDays(1);
        $id = $this->saveHidden($until);
        $this->moveClockTo($until->releaseAt->modify('+1 second'));
        // Only the class decides - its constructor's arguments do not matter here
        $refusal = new \ReflectionClass($exceptionClass)->newInstanceWithoutConstructor();

        $outcome = $this->handlerRefusingTheAddWith($refusal)(new ReleaseHiddenResult($id));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

        self::assertSame($expected, $outcome);
        $row = $this->hiddenRow($id);
        self::assertNotNull($row);
        self::assertSame($failure === null ? 'waiting' : 'needs_attention', $row['status']);
        self::assertSame($failure, $row['failure']);
        self::assertNull($this->resultRow($id));
    }

    public function testAResultShownAndDeletedSinceIsNeverAddedAgain(): void
    {
        $until = $this->inDays(1);
        $id = $this->saveHidden($until);
        // An earlier release added it and broke off before the row went; its owner deleted the result since
        $this->db()->executeStatement(
            "INSERT INTO solving_time_graveyard (id, solving_time_id, player_id, deleted_at, deleted_via, snapshot) VALUES (:grave, :id, :player, " . TestClock::SQL_NOW . ", 'web', '{}'::jsonb)",
            ['grave' => Uuid::uuid7()->toString(), 'id' => $id, 'player' => PlayerFixture::PLAYER_REGULAR],
        );
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($id));
        self::assertNull($this->resultRow($id), 'Deleted by its owner - stays deleted.');
        self::assertNull($this->hiddenRow($id));
        self::assertTrue(self::getContainer()->get(SolvingTimeGraveyardRepository::class)->holds($id));
    }

    public function testAStoredFormThatCanNotBeReadIsTheOwnersToDecideNeverAThrow(): void
    {
        $until = $this->inDays(1);
        $id = $this->saveHidden($until);
        $this->db()->executeStatement("UPDATE hidden_result SET payload = jsonb_set(payload, '{v}', '99') WHERE id = :id", ['id' => $id]);
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        // As the async worker gets it - nothing thrown, so nothing goes to the failed transport
        $this->bus()->dispatch(new Envelope(new ReleaseHiddenResultWhenDue($id, $until->releaseAt), [new ReceivedStamp('async')]));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

        $row = $this->hiddenRow($id);
        self::assertNotNull($row);
        self::assertSame('needs_attention', $row['status']);
        self::assertSame('refused', $row['failure']);
        self::assertNull($this->resultRow($id));
    }

    public function testThePuzzleACompetitionKeepsSecretIsNotNamedInTheBlock(): void
    {
        $code = $this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $id = $this->saveHidden(payloadOverrides: ['groupPlayers' => ['#' . self::text($code)]]);
        // The puzzle became a secret (not yet approved) competition puzzle of somebody else meanwhile
        $this->db()->executeStatement('UPDATE puzzle SET hide_until = :later, approved = false, added_by_user_id = :other WHERE id = :id', [
            'other' => PlayerFixture::PLAYER_PRIVATE,
            'later' => $this->clock()->now()->modify('+10 days')->format('Y-m-d H:i:s'),
            'id' => PuzzleFixture::PUZZLE_1500_02,
        ]);
        $name = self::text($this->db()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_1500_02]));

        $rows = array_values(array_filter(
            self::getContainer()->get(GetHiddenResults::class)->forPlayer(PlayerFixture::PLAYER_WITH_FAVORITES),
            static fn ($row): bool => $row->id === $id,
        ));

        self::assertCount(1, $rows);
        self::assertTrue($rows[0]->secretPuzzle);
        self::assertNotSame($name, $rows[0]->puzzleName);
        self::assertSame('', $rows[0]->puzzleName);
        self::assertNull($rows[0]->puzzleImage);
        self::assertNull($rows[0]->manufacturerName);
    }

    private function release(string $id): mixed
    {
        $outcome = $this->bus()->dispatch(new ReleaseHiddenResult($id))->last(HandledStamp::class)?->getResult();
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

        return $outcome;
    }

    /**
     * The real handler, with a bus on which the add is refused with $refusal (wrapped as Messenger does) - every
     * other message goes through as usual.
     */
    private function handlerRefusingTheAddWith(\Throwable $refusal): ReleaseHiddenResultHandler
    {
        return $this->handlerWith(AddPuzzleSolvingTime::class, $refusal);
    }

    /**
     * The real handler, with a bus on which $refusedClass is refused with $refusal (wrapped as Messenger does) - every
     * other message goes through as usual. The photo row's own bus refuses the same (StoreResultPhotos).
     *
     * @param class-string $refusedClass
     */
    private function handlerWith(string $refusedClass, \Throwable $refusal): ReleaseHiddenResultHandler
    {
        $container = self::getContainer();
        $bus = new readonly class ($this->bus(), $refusedClass, $refusal) implements MessageBusInterface {
            /**
             * @param class-string $refusedClass
             */
            public function __construct(
                private MessageBusInterface $inner,
                private string $refusedClass,
                private \Throwable $refusal,
            ) {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ($message instanceof $this->refusedClass) {
                    throw new HandlerFailedException(new Envelope($message), [$this->refusal]);
                }

                return $this->inner->dispatch($message, $stamps);
            }
        };

        $resultPhotosForm = new ResultPhotosForm(
            $container->get(PhotoStash::class),
            $container->get(PuzzleSolvingTimeRepository::class),
            $bus,
            $container->get(TranslatorInterface::class),
            $container->get(LoggerInterface::class),
            enabled: true,
            directPhotoUploads: true,
        );

        return new ReleaseHiddenResultHandler(
            $container->get(HiddenResultRepository::class),
            $container->get(HiddenResultPhotoStorage::class),
            $container->get(PhotoStash::class),
            $container->get(CustomValuesOfAddedResult::class),
            $resultPhotosForm,
            $bus,
            $container->get(ManagerRegistry::class),
            $container->get(ClockInterface::class),
            $container->get(LoggerInterface::class),
            $container->get(SecretPuzzleAccess::class),
            $container->get(SolvingTimeGraveyardRepository::class),
        );
    }
}
