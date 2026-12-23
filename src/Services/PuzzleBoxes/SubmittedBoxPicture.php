<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\ChangePuzzleBoxPicture;
use SpeedPuzzling\Web\Value\PuzzleBoxPhoto;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * "Picture of the box" (admin/_puzzle_box_picture.html.twig), saved after the box itself: a picture that cannot be used
 * never takes the moderator's answer about the box with it.
 */
readonly final class SubmittedBoxPicture
{
    public const string CHOICE = 'picture';
    public const string PHOTO = 'picture_photo';
    public const string NONE = 'none';

    public function __construct(
        private MessageBusInterface $messageBus,
        private ValidatorInterface $validator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return null|string What to tell the moderator, null when all went well
     */
    public function save(Request $request, string $boxId, string $moderatorId): null|string
    {
        $photo = $request->files->get(self::PHOTO);
        $choice = $request->request->getString(self::CHOICE);

        if ($photo instanceof UploadedFile) {
            $violations = $this->validator->validate($photo, PuzzleBoxPhoto::constraint());

            if (count($violations) > 0) {
                return 'The box is saved, its picture is not: use a photo (JPG, PNG, WebP or HEIC) that is not too big.';
            }

            return $this->change(new ChangePuzzleBoxPicture($boxId, $moderatorId, photo: $photo));
        }

        return match (true) {
            $choice === self::NONE => $this->change(new ChangePuzzleBoxPicture($boxId, $moderatorId)),
            Uuid::isValid($choice) => $this->change(new ChangePuzzleBoxPicture($boxId, $moderatorId, pictureOfPuzzleId: $choice)),
            // Nothing sent, or "the one it has"
            default => null,
        };
    }

    public function change(ChangePuzzleBoxPicture $message): null|string
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (HttpExceptionInterface $refusal) {
            // Routine: decided, undone or hidden meanwhile
            return 'The box has no new picture: ' . match (true) {
                $refusal instanceof PuzzleIsStillSecret => 'one of its puzzles is still hidden.',
                $refusal instanceof PuzzleBoxNotFound => 'the box is not there any more.',
                $refusal->getMessage() !== '' => $refusal->getMessage(),
                default => 'look at the box again.',
            };
        } catch (HandlerFailedException $exception) {
            if ($exception->getWrappedExceptions(FilesystemException::class, recursive: true) === []) {
                throw $exception;
            }

            $this->logger->warning('The picture of a box could not be stored', ['boxId' => $message->boxId, 'exception' => $exception]);

            return 'The box has no new picture: the photo could not be stored. Try again from the box.';
        }

        return null;
    }
}
