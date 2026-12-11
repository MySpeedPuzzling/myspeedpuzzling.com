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
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\SolvingTimeAlreadySaved;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdReused;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\DeleteHiddenResultObjects;
use SpeedPuzzling\Web\Message\FinishHiddenResultRelease;
use SpeedPuzzling\Web\Message\MarkHiddenResultNeedsAttention;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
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
 * - PuzzleNotRevealedYet - the puzzle went secret meanwhile: it keeps waiting (the sweep tries again);
 * - FirstTryAlreadyTaken - a first try was saved meanwhile: its owner decides ("Show it as not a first try");
 * - any other refusal of ours (a link or co-puzzler no longer possible): its owner decides;
 * - anything else (database, storage): it keeps waiting and a person looks (warning); the sweep tries again.
 */
#[AsMessageHandler]
readonly final class ReleaseHiddenResultHandler
{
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
        $payload = $hiddenResult->payload();
        $puzzleId = $hiddenResult->puzzle->id->toString();

        try {
            if ($userId === null) {
                return $this->needsAttention($id, HiddenResultFailure::Refused);
            }

            try {
                $this->messageBus->dispatch($this->addMessage($id, $userId, $puzzleId, $payload));
                $timeId = $id;
            } catch (\Throwable $exception) {
                $refusal = self::refusalOf($exception);

                if ($refusal instanceof SolvingTimeAlreadySaved) {
                    $timeId = $refusal->timeId;
                } else {
                    $this->freshEntityManager();

                    return $this->refused($id, $puzzleId, $refusal);
                }
            }

            // The form's own steps after the result - only for the result with this id (a twin saved by the add's
            // safety net keeps what it has)
            if ($timeId === $id) {
                $this->replayExtras($id, $playerId, $payload);
            }

            $this->messageBus->dispatch(new FinishHiddenResultRelease($id, $timeId));

            if ($payload->storedPaths() !== []) {
                $this->messageBus->dispatch(new DeleteHiddenResultObjects($payload->storedPaths()));
            }

            return HiddenResultReleaseOutcome::Released;
        } finally {
            $this->photoStorage->forget();
        }
    }

    public static function effectiveReleaseAt(HiddenResult $hiddenResult): DateTimeImmutable
    {
        return $hiddenResult->releaseRound !== null ? $hiddenResult->releaseRound->startsAt : $hiddenResult->releaseAt;
    }

    private function addMessage(string $id, string $userId, string $puzzleId, HiddenResultPayload $payload): AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime|AddPuzzleTracking
    {
        $timeId = Uuid::fromString($id);
        $cover = $payload->cover !== null ? $this->photoStorage->restore($payload->cover) : null;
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
     */
    private function replayExtras(string $id, string $playerId, HiddenResultPayload $payload): void
    {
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

                $photo = $payload->photos[(int) substr($ref, strlen(HiddenResultPayload::REF_PHOTO_PREFIX))] ?? null;
                $token = $photo !== null ? $this->stashed($photo->browserMetadata, $this->photoStorage->restore($photo), $playerId) : null;

                if ($token !== null) {
                    $refs[] = ResultPhotoRef::upload($token)->toString();
                }
            }

            $submitted[ResultPhotoRef::PRESENT_INPUT] = '1';
            $submitted[ResultPhotoRef::INPUT] = $refs;
        }

        $warnings = [...$warnings, ...$this->resultPhotosForm->saveSubmittedValues($submitted, $id, $playerId, newResult: true)];

        if ($warnings !== []) {
            $this->logger->info('A hidden result was shown without some of its extras', [
                'hidden_result_id' => $id,
                'told' => count($warnings),
            ]);
        }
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
        // waits for the reveal, the safety net tries again
        if ($refusal instanceof PuzzleNotRevealedYet || ($refusal instanceof PuzzleNotFound && $this->secretPuzzleAccess->pendingReveal($puzzleId) !== null)) {
            return HiddenResultReleaseOutcome::StillWaiting;
        }

        if ($refusal instanceof FirstTryAlreadyTaken) {
            return $this->needsAttention($id, HiddenResultFailure::FirstTryTaken);
        }

        if (str_starts_with($refusal::class, 'SpeedPuzzling\\Web\\Exceptions\\')) {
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
