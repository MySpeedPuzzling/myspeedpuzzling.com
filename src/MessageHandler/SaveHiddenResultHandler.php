<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\HiddenResult;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Exceptions\CanNotModifyOtherPlayersTime;
use SpeedPuzzling\Web\Exceptions\HiddenResultAlreadySaved;
use SpeedPuzzling\Web\Exceptions\HiddenResultRefused;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdTaken;
use SpeedPuzzling\Web\Exceptions\StopwatchCouldNotBeFinished;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\Query\GetOnlineProfileFacts;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenReleaseMoment;
use SpeedPuzzling\Web\Results\ResultPhotosOutcome;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultPhotoStorage;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultReleaseQueue;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use SpeedPuzzling\Web\Value\HiddenResultLimits;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenResultPhoto;
use SpeedPuzzling\Web\Value\ResultPhotoRef;
use SpeedPuzzling\Web\Value\ResultPhotoRefKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/hidden-results.md §3: the waiting row instead of a result. Every refusal comes before anything is
 * written; the photos are copied to private storage last and removed again when the save fails after all. A secret
 * round puzzle is accepted for a player who sees it (§8) - shown no earlier than its reveal.
 */
#[AsMessageHandler]
readonly final class SaveHiddenResultHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private StopwatchRepository $stopwatchRepository,
        private HiddenReleaseMoment $releaseMoment,
        private PuzzlersGrouping $puzzlersGrouping,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private PhotoStash $photoStash,
        private HiddenResultPhotoStorage $photoStorage,
        private HiddenResultReleaseQueue $releaseQueue,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private SecretPuzzleHides $secretPuzzleHides,
        private GetOnlineProfileFacts $getOnlineProfileFacts,
    ) {
    }

    /**
     * @throws HiddenResultAlreadySaved the same form again - nothing new
     * @throws HiddenResultRefused
     * @throws InvalidHiddenUntil
     * @throws SolvingTimeIdTaken
     * @throws StopwatchCouldNotBeFinished
     */
    public function __invoke(SaveHiddenResult $message): ResultPhotosOutcome
    {
        $id = $message->hiddenResultId->toString();
        $player = $this->playerRepository->get($message->playerId);
        $playerId = $player->id->toString();
        $now = $this->clock->now();

        // The id travels in the form: a row or a result with it means the same save arrived again
        $existing = $this->hiddenResultRepository->find($id);

        if ($existing !== null) {
            if ($existing->isTrackedBy($playerId) === false) {
                throw new SolvingTimeIdTaken();
            }

            throw new HiddenResultAlreadySaved($id);
        }

        $released = $this->puzzleSolvingTimeRepository->findById(Uuid::fromString($id));

        if ($released !== null) {
            if ($released->isTrackedBy($player) === false) {
                throw new SolvingTimeIdTaken();
            }

            throw new HiddenResultAlreadySaved($id, alreadyReleased: true);
        }

        $stopwatch = $this->stopwatch($message, $playerId);
        $puzzle = $this->puzzleRepository->get($message->puzzleId);

        // A secret competition puzzle (docs/features/hidden-results.md §8): hidden, only for a player who sees it (its
        // organisers, admins) - anybody else never learns it exists (PuzzleNotFound). Any valid moment is kept as
        // chosen: the release waits for the reveal (the add refuses before it), so it is never shown earlier
        // A participant of an online round with the puzzle (docs/features/online-competitions/venue-parts.md §1): the
        // second proof, read here - their confirmed result in that round - never the message's claim
        if ($message->onlineRoundId === null || $this->getOnlineProfileFacts->hasConfirmedOnlineResult($playerId, $message->onlineRoundId, $puzzle->id->toString()) === false) {
            $this->secretPuzzleAccess->assertPuzzleUsableBy($puzzle, $playerId);
        }

        [$hiddenUntil, $round] = $this->releaseMoment->confirm($message->hiddenUntil, $playerId);

        $waiting = $this->hiddenResultRepository->trackedBy($playerId);

        if (count($waiting) >= HiddenResultLimits::MAX_PER_PLAYER) {
            throw new HiddenResultRefused(HiddenResultRefused::TOO_MANY);
        }

        if ($message->payload->firstAttempt) {
            foreach ($waiting as $other) {
                if ($other->puzzle->id->equals($puzzle->id) && $other->readablePayload()?->firstAttempt === true) {
                    throw new HiddenResultRefused(HiddenResultRefused::FIRST_TRY_WAITING);
                }
            }
        }

        $members = array_values(array_filter(
            $this->puzzlersGrouping->registeredPlayerIds($message->payload->groupPlayers),
            static fn (string $memberId): bool => strtolower($memberId) !== $playerId,
        ));

        $stored = [];
        $notSaved = 0;

        try {
            $payload = $this->withPhotos($message, $playerId, $id, $stored, $notSaved);

            $hiddenResult = new HiddenResult(
                $message->hiddenResultId,
                $player,
                $puzzle,
                $members,
                $payload,
                $hiddenUntil,
                $round,
                $now,
            );

            // The puzzle the form just created secret with this save (docs/features/hidden-results.md §18): the row
            // owns its secrecy, and no date passes before its result - Change time, a round moved later and a release
            // that needs attention all wait. Only a puzzle still secret by AddPuzzle's own dates (the player's, new,
            // unapproved) - a public or a competition's puzzle is never touched
            if ($message->keepsPuzzleSecret) {
                // Fails closed: a new puzzle that can not be kept secret is never saved next to a hidden result
                if (
                    $puzzle->addedByUser?->id->equals($player->id) !== true
                    || $puzzle->approved
                    || $puzzle->isHiddenAt($now) === false
                    || $this->secretPuzzleHides->rowsOf($puzzle) !== []
                ) {
                    throw new HiddenResultRefused(HiddenResultRefused::PUZZLE_NOT_SECRET);
                }

                $puzzle->keepSecretForHiddenResult();
                $hiddenResult->takeOverPuzzleSecrecy();
            }

            $this->hiddenResultRepository->save($hiddenResult);

            // A stopwatch save finishes the stopwatch now: its time is saved, only not shown yet
            if ($stopwatch !== null && $stopwatch->status !== StopwatchStatus::Finished) {
                if ($stopwatch->status === StopwatchStatus::Running) {
                    $stopwatch->pause($now);
                }

                $stopwatch->finish($puzzle);
            }

            $this->releaseQueue->queue($id, $hiddenUntil->releaseAt);
        } catch (\Throwable $e) {
            $this->photoStorage->delete($stored);

            throw $e;
        }

        return new ResultPhotosOutcome($notSaved);
    }

    /**
     * @throws StopwatchCouldNotBeFinished
     */
    private function stopwatch(SaveHiddenResult $message, string $playerId): null|Stopwatch
    {
        if ($message->stopwatchId === null) {
            return null;
        }

        $stopwatch = $this->stopwatchRepository->get($message->stopwatchId);

        if ($stopwatch->player->id->toString() !== $playerId) {
            throw new CanNotModifyOtherPlayersTime();
        }

        if ($stopwatch->status === StopwatchStatus::NotStarted) {
            throw new StopwatchCouldNotBeFinished();
        }

        return $stopwatch;
    }

    /**
     * The cover (the form's own photo) and photos 2-5 (background uploads) copied to private storage, the photo row in
     * the order the player left it. A background upload that cannot be read back is left out (as StoreResultPhotos
     * would have) and counted - the player is told.
     *
     * @param list<string> $stored filled with every object written
     * @param int $notSaved counts the photos left out
     */
    private function withPhotos(SaveHiddenResult $message, string $playerId, string $id, array &$stored, int &$notSaved): HiddenResultPayload
    {
        $index = 0;
        $cover = null;

        if ($message->cover !== null && $message->cover->isValid()) {
            $cover = $this->photoStorage->keep($message->cover, $playerId, $id, $index++, $message->coverBrowserMetadata);
            $stored[] = $cover->path;
        }

        if ($message->photoRefs === null) {
            return $message->payload->withPhotos($cover, null, []);
        }

        $order = [];
        /** @var list<HiddenResultPhoto> $photos */
        $photos = [];

        foreach ($message->photoRefs as $refString) {
            $ref = ResultPhotoRef::tryFrom($refString);

            if ($ref === null) {
                continue;
            }

            if ($ref->kind === ResultPhotoRefKind::Form) {
                if ($cover !== null && $order === []) {
                    $order[] = HiddenResultPayload::REF_COVER;
                }

                continue;
            }

            if ($ref->kind !== ResultPhotoRefKind::Upload) {
                continue;
            }

            $token = (string) $ref->value;
            $file = $this->photoStash->restore($token, $playerId);

            if ($file === null) {
                $notSaved++;
                $this->logger->info('A photo of a hidden result uploaded in the background could not be read back', [
                    'hidden_result_id' => $id,
                ]);

                continue;
            }

            $photo = $this->photoStorage->keep($file, $playerId, $id, $index++, $this->photoStash->browserMetadata($token, $playerId));
            $stored[] = $photo->path;
            $order[] = HiddenResultPayload::REF_PHOTO_PREFIX . count($photos);
            $photos[] = $photo;
        }

        return $message->payload->withPhotos($cover, $order, $photos);
    }
}
