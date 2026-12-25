<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\HiddenResult;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\InvalidPiecesPlaced;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\SolvingTimeAlreadySaved;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdReused;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdTaken;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTypedTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultRoundNotIdentified;
use SpeedPuzzling\Web\Exceptions\UnfinishedTotalTimeWithinLimit;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\DeleteHiddenResultObjects;
use SpeedPuzzling\Web\Message\FinishHiddenResultRelease;
use SpeedPuzzling\Web\Message\KeepPuzzleOfHiddenResultSecret;
use SpeedPuzzling\Web\Message\RevealPuzzleOfHiddenResult;
use SpeedPuzzling\Web\Message\MarkHiddenResultNeedsAttention;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\SolvingTimeGraveyardRepository;
use SpeedPuzzling\Web\Services\CustomFields\CustomValuesOfAddedResult;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultPhotoStorage;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosForm;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\HiddenResultFailure;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenResultReleaseOutcome;
use SpeedPuzzling\Web\Value\HiddenResultStatus;
use SpeedPuzzling\Web\Value\ResultPhotoRef;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/hidden-results.md §5: the release is exactly a normal add - the unchanged add message with the row's
 * id, then the form's "after the result" steps (own fields, photos 2-5, "Show to others"), then the row goes and its
 * owner is told. Outside a transaction: each write is a message of its own.
 *
 * A refusal of the add is sorted:
 * - SolvingTimeAlreadySaved - a release that broke off after the add (or a resend): done, with that result;
 * - PuzzleNotRevealedYet - a competition keeps the puzzle secret (an organiser's test of a round puzzle, or it went
 *   secret meanwhile): it waits for the reveal, quietly (asked before the photos are read back, too);
 * - FirstTryAlreadyTaken - a first try was saved meanwhile: its owner decides ("Show it as not a first try");
 * - a refusal listed in PERMANENT_REFUSALS (a link or co-puzzler no longer possible, too fast…): its owner decides;
 * - anything else (database, storage, a refusal not known to be final): it keeps waiting and a person looks
 *   (warning); the sweep tries again.
 * Before the add: an unreadable payload = its owner decides; a result with this id deleted since = the row goes;
 * a kept photo that can not be read now = it keeps waiting (never released without it).
 */
#[AsMessageHandler]
readonly final class ReleaseHiddenResultHandler
{
    private const string COVER = 'cover';

    /**
     * What the three add handlers (and the services they call) refuse for good - the same submit would be refused
     * again, so its owner decides (Change time / Delete). FirstTryAlreadyTaken has its own button; PuzzleNotFound
     * while a competition keeps the puzzle secret waits. Anything not listed keeps waiting (warning; the safety net
     * tries again) - a needs-attention row is never tried again by itself.
     */
    private const array PERMANENT_REFUSALS = [
        CanNotAssembleEmptyGroup::class,
        PlayerNotFound::class,
        PuzzleNotFound::class,
        CompetitionRoundNotFound::class,
        SuspiciousPpm::class,
        SolvingTimeIdTaken::class,
        InvalidPiecesPlaced::class,
        UnfinishedTotalTimeWithinLimit::class,
        UnfinishedResultNeedsTimeLimit::class,
        UnfinishedResultNeedsTypedTimeLimit::class,
        UnfinishedResultRoundNotIdentified::class,
    ];

    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private HiddenResultPhotoStorage $photoStorage,
        private PhotoStash $photoStash,
        private CustomValuesOfAddedResult $customValuesOfAddedResult,
        private ResultPhotosForm $resultPhotosForm,
        private MessageBusInterface $messageBus,
        private ManagerRegistry $doctrine,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private SolvingTimeGraveyardRepository $solvingTimeGraveyardRepository,
    ) {
    }

    public function __invoke(ReleaseHiddenResult $message): HiddenResultReleaseOutcome
    {
        $hiddenResult = $this->hiddenResultRepository->find($message->hiddenResultId);

        if ($hiddenResult === null) {
            return HiddenResultReleaseOutcome::Nothing;
        }

        if ($message->evenIfNotDue === false) {
            // A refused release waits for its owner - never tried again by itself
            if ($hiddenResult->status !== HiddenResultStatus::Waiting) {
                return HiddenResultReleaseOutcome::Nothing;
            }

            if (self::effectiveReleaseAt($hiddenResult) > $this->clock->now()) {
                return HiddenResultReleaseOutcome::StillWaiting;
            }
        }

        $id = $hiddenResult->id->toString();
        $playerId = $hiddenResult->player->id->toString();
        $userId = $hiddenResult->player->userId;
        $puzzleId = $hiddenResult->puzzle->id->toString();

        try {
            // Read inside the guard: a payload that can not be read (an unknown version) is its owner's to decide -
            // never an exception on every try (the delayed message would end in the failed transport)
            try {
                $payload = $hiddenResult->payload();
            } catch (\Throwable $exception) {
                $this->logger->warning('A hidden result\'s stored form could not be read - its owner decides', [
                    'hidden_result_id' => $id,
                    'exception' => $exception,
                ]);

                return $this->needsAttention($id, HiddenResultFailure::Refused);
            }

            if ($userId === null) {
                return $this->needsAttention($id, HiddenResultFailure::Refused);
            }

            // The result was added before and deleted since (the release broke off before the row went): the owner
            // deleted it - never add it again under the same id
            if ($this->solvingTimeGraveyardRepository->holds($id)) {
                $this->logger->info('A hidden result was shown and deleted before its row went - the row goes now', [
                    'hidden_result_id' => $id,
                ]);
                // It was shown once: its puzzle (§18) is out with it
                if ($this->ownsPuzzleSecrecy($hiddenResult)) {
                    $this->messageBus->dispatch(new RevealPuzzleOfHiddenResult($id));
                }

                $this->messageBus->dispatch(new FinishHiddenResultRelease($id, $id));
                $this->deleteObjects($payload->storedPaths());

                return HiddenResultReleaseOutcome::Released;
            }

            // The row (or another waiting row of the player on the same puzzle - the first one shown takes it) owns
            // its new puzzle's secrecy (docs/features/hidden-results.md §18): the photos are read back first (nothing
            // is revealed for a release that would wait for storage), then the puzzle comes out right before the add -
            // and goes back into hiding on any outcome but a shown result, an exception included
            $revealedPuzzle = false;
            $photos = null;

            if ($this->ownsPuzzleSecrecy($hiddenResult)) {
                $photos = $this->restoredPhotos($id, $payload);

                if ($photos === null) {
                    return HiddenResultReleaseOutcome::StillWaiting;
                }

                $this->messageBus->dispatch(new RevealPuzzleOfHiddenResult($id));
                $revealedPuzzle = true;
            }

            try {
                // A competition still keeps the puzzle secret (an organiser's test, docs/features/hidden-results.md
                // §8, or a puzzle that became secret meanwhile): the add would refuse it - it waits, quietly, without
                // reading its photos back on every sweep. No statement while the puzzle is not hidden
                if ($this->waitsForReveal($hiddenResult)) {
                    return $this->keepPuzzleSecretIf($revealedPuzzle, $id, HiddenResultReleaseOutcome::WaitingForReveal);
                }

                // Every kept photo is read back first: a photo that can not be read now (storage hiccup) must not be
                // released without - it would be gone for ever once the row and its objects go
                $photos ??= $this->restoredPhotos($id, $payload);

                if ($photos === null) {
                    return HiddenResultReleaseOutcome::StillWaiting;
                }

                try {
                    $this->messageBus->dispatch(self::addMessage($id, $userId, $puzzleId, $payload, $photos[self::COVER] ?? null));
                    $timeId = $id;
                } catch (\Throwable $exception) {
                    $refusal = self::refusalOf($exception);

                    if ($refusal instanceof SolvingTimeAlreadySaved) {
                        $timeId = $refusal->timeId;
                    } else {
                        $this->freshEntityManager();

                        return $this->keepPuzzleSecretIf($revealedPuzzle, $id, $this->refused($id, $puzzleId, $refusal));
                    }
                }
            } catch (\Throwable $exception) {
                if ($revealedPuzzle) {
                    $this->freshEntityManager();
                    $this->messageBus->dispatch(new KeepPuzzleOfHiddenResultSecret($id));
                }

                throw $exception;
            }

            // The form's own steps after the result - only for the result with this id (a twin saved by the add's
            // safety net keeps what it has)
            $handedOver = [];

            if ($timeId === $id) {
                if ($payload->cover !== null) {
                    $handedOver[] = $payload->cover->path;
                }

                $handedOver = [...$handedOver, ...$this->replayExtras($id, $playerId, $payload, $photos)];
            }

            $this->messageBus->dispatch(new FinishHiddenResultRelease($id, $timeId));

            // Only what reached the result (or the player's photo stash on its way there) - anything else stays
            $kept = array_values(array_diff($payload->storedPaths(), $handedOver));

            if ($kept !== []) {
                $this->logger->warning('Photos of a shown hidden result were not handed over - their copies stay in storage', [
                    'hidden_result_id' => $id,
                    'paths' => $kept,
                ]);
            }

            $this->deleteObjects($handedOver);

            return HiddenResultReleaseOutcome::Released;
        } finally {
            $this->photoStorage->forget();
        }
    }

    /**
     * Every stored photo as a file, keyed by self::COVER or its index among photos 2-5 - null when any of them can
     * not be read now (warned by the storage; the release keeps waiting, the safety net tries again).
     *
     * @return null|array<string|int, UploadedFile>
     */
    private function restoredPhotos(string $id, HiddenResultPayload $payload): null|array
    {
        $files = [];

        if ($payload->cover !== null) {
            $file = $this->photoStorage->restore($payload->cover);

            if ($file === null) {
                return $this->photosUnreadable($id, $payload->cover->path);
            }

            $files[self::COVER] = $file;
        }

        foreach ($payload->photos as $index => $photo) {
            $file = $this->photoStorage->restore($photo);

            if ($file === null) {
                return $this->photosUnreadable($id, $photo->path);
            }

            $files[$index] = $file;
        }

        return $files;
    }

    private function photosUnreadable(string $id, string $path): null
    {
        $this->logger->warning('A photo of a due hidden result could not be read - it keeps waiting', [
            'hidden_result_id' => $id,
            'path' => $path,
        ]);

        return null;
    }

    /**
     * @param list<string> $paths
     */
    private function deleteObjects(array $paths): void
    {
        if ($paths !== []) {
            $this->messageBus->dispatch(new DeleteHiddenResultObjects($paths));
        }
    }

    /**
     * The row, or another waiting row of the same player on the same puzzle, keeps the new puzzle secret (§18) - any
     * of them shown first brings it out (RevealPuzzleOfHiddenResult moves the ownership to the row it shows).
     */
    private function ownsPuzzleSecrecy(HiddenResult $hiddenResult): bool
    {
        if ($hiddenResult->keepsPuzzleSecret) {
            return true;
        }

        return $this->hiddenResultRepository->puzzleSecrecyKeptBy($hiddenResult->player->id->toString(), $hiddenResult->puzzle->id->toString()) !== null;
    }

    /**
     * A release that revealed the row's own puzzle and did not show the result: the puzzle goes back into hiding
     * (docs/features/hidden-results.md §18) - never public without its result.
     */
    private function keepPuzzleSecretIf(bool $revealedPuzzle, string $id, HiddenResultReleaseOutcome $outcome): HiddenResultReleaseOutcome
    {
        if ($revealedPuzzle) {
            $this->messageBus->dispatch(new KeepPuzzleOfHiddenResultSecret($id));
        }

        return $outcome;
    }

    /**
     * The add's own rule (SecretPuzzleAccess::assertWritableBy() refuses everybody while it holds), asked up front.
     */
    private function waitsForReveal(HiddenResult $hiddenResult): bool
    {
        return $hiddenResult->puzzle->isHiddenAt($this->clock->now())
            && $this->secretPuzzleAccess->pendingReveal($hiddenResult->puzzle->id->toString()) !== null;
    }

    public static function effectiveReleaseAt(HiddenResult $hiddenResult): DateTimeImmutable
    {
        return $hiddenResult->releaseRound !== null ? $hiddenResult->releaseRound->startsAt : $hiddenResult->releaseAt;
    }

    /**
     * The add message a row is released with - public for HiddenResultPayloadParityTest (a payload built from an add
     * message must give that message back).
     */
    public static function addMessage(string $id, string $userId, string $puzzleId, HiddenResultPayload $payload, null|UploadedFile $cover): AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime|AddPuzzleTracking
    {
        $timeId = Uuid::fromString($id);
        $coverMetadata = $payload->cover?->browserMetadata;

        return match ($payload->kind) {
            HiddenResultKind::Finished => new AddPuzzleSolvingTime(
                timeId: $timeId,
                userId: $userId,
                puzzleId: $puzzleId,
                competitionId: $payload->competitionId,
                time: (string) $payload->time,
                comment: $payload->comment,
                finishedPuzzlesPhoto: $cover,
                groupPlayers: $payload->groupPlayers,
                finishedAt: $payload->finishedAt,
                firstAttempt: $payload->firstAttempt,
                unboxed: $payload->unboxed,
                roundId: $payload->roundId,
                teamName: $payload->teamName,
                firstTryResolution: $payload->firstTryResolution,
                createdVia: $payload->createdVia,
                stopwatchId: null,
                duplicateConfirmed: $payload->duplicateConfirmed,
                paceConfirmedExpectedSeconds: $payload->paceConfirmedExpectedSeconds,
                seriesId: $payload->seriesId,
                finishedPuzzlesPhotoBrowserMetadata: $coverMetadata,
            ),
            HiddenResultKind::Unfinished => new AddUnfinishedPuzzleSolvingTime(
                timeId: $timeId,
                userId: $userId,
                puzzleId: $puzzleId,
                competitionId: $payload->competitionId,
                piecesPlaced: (int) $payload->piecesPlaced,
                totalTime: $payload->time,
                comment: $payload->comment,
                finishedPuzzlesPhoto: $cover,
                groupPlayers: $payload->groupPlayers,
                finishedAt: $payload->finishedAt,
                firstAttempt: $payload->firstAttempt,
                unboxed: $payload->unboxed,
                roundId: $payload->roundId,
                teamName: $payload->teamName,
                firstTryResolution: $payload->firstTryResolution,
                createdVia: $payload->createdVia,
                stopwatchId: null,
                seriesId: $payload->seriesId,
                finishedPuzzlesPhotoBrowserMetadata: $coverMetadata,
                timeLimitMinutes: $payload->timeLimitMinutes,
                keptGoingSeconds: $payload->keptGoingSeconds,
            ),
            HiddenResultKind::Relax => new AddPuzzleTracking(
                trackingId: $timeId,
                userId: $userId,
                puzzleId: $puzzleId,
                comment: $payload->comment,
                finishedPuzzlesPhoto: $cover,
                groupPlayers: $payload->groupPlayers,
                finishedAt: $payload->finishedAt,
                teamName: $payload->teamName,
                createdVia: $payload->createdVia,
                finishedPuzzlesPhotoBrowserMetadata: $coverMetadata,
                unboxed: $payload->unboxed,
            ),
        };
    }

    /**
     * The own fields, photos 2-5 and "Show to others" - through the very code the add form saves them with. Never
     * throws; what could not be kept is logged (the owner is not on the page to be told).
     *
     * @param array<string|int, UploadedFile> $photos restoredPhotos()
     * @return list<string> the stored paths of photos 2-5 handed over (saved with the result - none when the photo row
     *     told of any problem)
     */
    private function replayExtras(string $id, string $playerId, HiddenResultPayload $payload, array $photos): array
    {
        $handedOver = [];
        $warnings = $this->customValuesOfAddedResult->save($playerId, $id, $payload->customValues);

        $submitted = [];

        if ($payload->photosPublic !== null) {
            $submitted['result_photos_public'] = $payload->photosPublic ? '1' : '0';
        }

        if ($payload->photoRefs !== null) {
            $refs = [];

            foreach ($payload->photoRefs as $ref) {
                if ($ref === HiddenResultPayload::REF_COVER) {
                    $refs[] = ResultPhotoRef::form()->toString();

                    continue;
                }

                $index = (int) substr($ref, strlen(HiddenResultPayload::REF_PHOTO_PREFIX));
                $photo = $payload->photos[$index] ?? null;
                $token = $photo !== null ? $this->stashed($photo->browserMetadata, $photos[$index] ?? null, $playerId) : null;

                if ($photo !== null && $token !== null) {
                    $refs[] = ResultPhotoRef::upload($token)->toString();
                    $handedOver[] = $photo->path;
                }
            }

            $submitted[ResultPhotoRef::PRESENT_INPUT] = '1';
            $submitted[ResultPhotoRef::INPUT] = $refs;
        }

        $photoWarnings = $this->resultPhotosForm->saveSubmittedValues($submitted, $id, $playerId, newResult: true);
        $warnings = [...$warnings, ...$photoWarnings];

        // The photo row told of a problem: photos 2-5 may sit only in the stash (gone in 24 h) - their copies stay
        if ($photoWarnings !== []) {
            $handedOver = [];
        }

        if ($warnings !== []) {
            $this->logger->info('A hidden result was shown without some of its extras', [
                'hidden_result_id' => $id,
                'told' => count($warnings),
            ]);
        }

        return $handedOver;
    }

    private function stashed(null|UploadedImageMetadata $metadata, null|UploadedFile $file, string $playerId): null|string
    {
        if ($file === null) {
            return null;
        }

        return $this->photoStash->keep($file, $playerId, $metadata)?->token;
    }

    private function refused(string $id, string $puzzleId, \Throwable $refusal): HiddenResultReleaseOutcome
    {
        if ($refusal instanceof SolvingTimeIdReused) {
            // A result with this id holds another entry of the same player: what the row would add is there in some
            // form - never a second one. The row goes, its owner is told what is on their profile.
            $this->logger->warning('A hidden result met a different result with its id - the row is dropped', [
                'hidden_result_id' => $id,
                'exception' => $refusal,
            ]);

            $this->messageBus->dispatch(new FinishHiddenResultRelease($id, $id));

            return HiddenResultReleaseOutcome::Released;
        }

        // A competition keeps the puzzle secret now (it may even hide it from the player: PuzzleNotFound) - the result
        // waits for the reveal, the safety net tries again (made secret between waitsForReveal() and the add)
        if ($refusal instanceof PuzzleNotRevealedYet || ($refusal instanceof PuzzleNotFound && $this->secretPuzzleAccess->pendingReveal($puzzleId) !== null)) {
            return HiddenResultReleaseOutcome::WaitingForReveal;
        }

        if ($refusal instanceof FirstTryAlreadyTaken) {
            return $this->needsAttention($id, HiddenResultFailure::FirstTryTaken);
        }

        if (in_array($refusal::class, self::PERMANENT_REFUSALS, true)) {
            $this->logger->info('The release of a hidden result was refused - its owner decides', [
                'hidden_result_id' => $id,
                'exception' => $refusal,
            ]);

            return $this->needsAttention($id, HiddenResultFailure::Refused);
        }

        $this->logger->warning('A hidden result could not be shown - it keeps waiting', [
            'hidden_result_id' => $id,
            'exception' => $refusal,
        ]);

        return HiddenResultReleaseOutcome::StillWaiting;
    }

    private function needsAttention(string $id, HiddenResultFailure $failure): HiddenResultReleaseOutcome
    {
        $this->messageBus->dispatch(new MarkHiddenResultNeedsAttention($id, $failure));

        return HiddenResultReleaseOutcome::NeedsAttention;
    }

    private static function refusalOf(\Throwable $exception): \Throwable
    {
        while ($exception instanceof HandlerFailedException) {
            $wrapped = $exception->getWrappedExceptions();
            $first = reset($wrapped);

            if ($first === false) {
                break;
            }

            $exception = $first;
        }

        return $exception;
    }

    /**
     * A refused add leaves what it changed in the entity manager (or closes it, when its flush failed) - the messages
     * after it must not write that.
     */
    private function freshEntityManager(): void
    {
        $manager = $this->doctrine->getManager();

        if ($manager instanceof EntityManagerInterface && $manager->isOpen() === false) {
            $this->doctrine->resetManager();

            return;
        }

        $manager->clear();
    }
}
