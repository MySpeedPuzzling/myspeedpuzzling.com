<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Exceptions\CanNotModifyOtherPlayersTime;
use SpeedPuzzling\Web\Message\AddPhotoToResult;
use SpeedPuzzling\Web\Message\AppendResultPhoto;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * docs/features/result-picture.md - see AddPhotoToResult. Reads and stores only; the rows are AppendResultPhoto's.
 */
#[AsMessageHandler]
readonly final class AddPhotoToResultHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private ResultPhotoRepository $resultPhotoRepository,
        private ValidatorInterface $validator,
        private ImageOptimizer $imageOptimizer,
        private Filesystem $filesystem,
        private MessageBusInterface $messageBus,
        private DeleteUnreferencedStoredFiles $deleteUnreferencedStoredFiles,
    ) {
    }

    public function __invoke(AddPhotoToResult $message): bool
    {
        $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);

        if ($solvingTime->canBeModifiedBy($this->playerRepository->get($message->playerId)) === false) {
            throw new CanNotModifyOtherPlayersTime();
        }

        if (count($this->validator->validate($message->photo, FinishedPuzzlePhoto::constraint())) > 0) {
            return false;
        }

        $extension = $message->photo->guessExtension() ?? 'jpg';

        try {
            $metadata = $this->imageOptimizer->optimize($message->photo->getPathname());
        } catch (\ImagickException) {
            // A damaged file that passed for a picture
            return false;
        }

        $path = sprintf('players/%s/%s-%s.%s', $solvingTime->tracker()->id->toString(), $solvingTime->id->toString(), $message->token, $extension);

        // Sent again after a lost answer: a stored picture never changes
        if ($solvingTime->finishedPuzzlePhoto === $path || in_array($path, array_column($this->resultPhotoRepository->ofSolvingTime($solvingTime), 'path'), true)) {
            return true;
        }

        $stream = fopen($message->photo->getPathname(), 'rb');

        if ($stream === false) {
            return false;
        }

        try {
            $this->filesystem->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $appended = false;

        try {
            $appended = $this->messageBus->dispatch(new AppendResultPhoto(
                solvingTimeId: $message->solvingTimeId,
                playerId: $message->playerId,
                path: $path,
                metadata: $metadata?->toArray(),
                achievementsLater: $message->achievementsLater,
                onlyWithoutPhoto: $message->onlyWithoutPhoto,
            ))->last(HandledStamp::class)?->getResult() === true;
        } finally {
            if ($appended === false) {
                ($this->deleteUnreferencedStoredFiles)([$path]);
            }
        }

        return $appended;
    }
}
