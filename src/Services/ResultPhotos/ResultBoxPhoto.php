<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPhotos;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingSuggestions;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Query\GetPuzzleRecord;
use SpeedPuzzling\Web\Query\IsBoxPhotoMissing;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Results\ResultBoxPhotoState;
use SpeedPuzzling\Web\Results\ResultPhotoTile;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\FinishedPuzzlePhoto;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "The box" beside the photos of the finished puzzle in the add/edit-time form (docs/features/result-photos.md "The photo
 * of the box"): asked only while the puzzle has no picture of its box, and sent as the same suggestion "Suggest a change"
 * sends - a moderator checks it.
 *
 * Beside the form like the photo row (ResultPhotosForm): plain inputs no form child knows, only the token of a background
 * upload, and a last step after the result is saved that never throws - whatever happens to the box, the result stays saved
 * and the player is told on the next page. The kill switch `BOX_PHOTO_IN_ADD_FORM` (docs/features/feature_flags.md)
 * removes the field.
 */
readonly final class ResultBoxPhoto
{
    /** `box_photo[token]`, `box_photo[id]`, `box_photo[left_out]` - written by box_photo_controller.js */
    public const string REQUEST_KEY = 'box_photo';

    // What the suggestion's own form takes (ProposePuzzleChangesFormData::$boxPhoto) - every other photo becomes a JPEG
    private const array KEPT_AS_IT_IS = ['image/jpeg', 'image/png', 'image/webp'];
    private const int LONGER_SIDE = 2000;
    private const int JPEG_QUALITY = 85;

    public function __construct(
        private ResultPhotosForm $resultPhotosForm,
        private IsBoxPhotoMissing $isBoxPhotoMissing,
        private GetPuzzleRecord $getPuzzleRecord,
        private PuzzleChangeRequestRepository $puzzleChangeRequestRepository,
        private PhotoStash $photoStash,
        private ImageOptimizer $imageOptimizer,
        private ValidatorInterface $validator,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire(param: 'boxPhotoInAddForm')]
        private bool $enabled,
    ) {
    }

    /**
     * Not without the photo row it stands in, nor without background uploads - a file of the box never travels with the form
     */
    public function isEnabled(): bool
    {
        return $this->enabled && $this->resultPhotosForm->isEnabled();
    }

    /**
     * Whether the form asks for the box of the puzzle. "No" says nothing about why: it has a picture, one waits for a
     * moderator already, a competition keeps the puzzle secret, there is no such puzzle. Never throws.
     */
    public function isAskedFor(string $puzzleId): bool
    {
        if ($this->isEnabled() === false) {
            return false;
        }

        try {
            return $this->isBoxPhotoMissing->ofPuzzle($puzzleId);
        } catch (\Throwable $exception) {
            $this->logger->warning('Whether to ask for the photo of a box could not be found out - it is not asked for', [
                'puzzleId' => $puzzleId,
                'exception' => $exception,
            ]);

            return false;
        }
    }

    /**
     * The field as the form opens, null = switched off (the form is then as it was before). Never throws.
     *
     * @param null|string $puzzleId the puzzle the form holds - null, or a typed name, when there is none yet
     */
    public function forForm(Request $request, string $playerId, null|string $puzzleId): null|ResultBoxPhotoState
    {
        if ($this->isEnabled() === false) {
            return null;
        }

        try {
            $puzzleId = $puzzleId !== null && Uuid::isValid($puzzleId) ? strtolower($puzzleId) : null;
            $sent = self::sent($request);
            $token = $sent['token'] ?? '';
            $kept = $token !== '' ? $this->photoStash->describe($token, $playerId) : null;

            if ($kept !== null && $kept->hasPreview === false) {
                $file = $this->photoStash->restore($token, $playerId);
                $kept = $file !== null ? $this->photoStash->addPreview($token, $playerId, $file) ?? $kept : $kept;
            }

            return new ResultBoxPhotoState(
                suggestionId: self::suggestionId($sent),
                puzzleId: $puzzleId,
                asked: $puzzleId !== null && $this->isAskedFor($puzzleId),
                kept: $kept !== null ? ResultPhotoTile::kept($kept->token, $kept->hasPreview) : null,
                lost: $token !== '' && $kept === null,
            );
        } catch (\Throwable $exception) {
            $this->logger->warning('The field for the photo of the box could not be prepared - the form is shown without it', [
                'exception' => $exception,
            ]);

            return null;
        }
    }

    /**
     * After everything of the result - also when the form was sent again. Never throws; the caller has built its answer
     * before. Not to be called for a hidden result: the suggestion carries the player's name, a moderator would learn of it.
     *
     * @param null|string $puzzleId the puzzle the result was saved on
     * @param null|string $addedPuzzleId the puzzle this form created, null when it chose a known one - a new puzzle's photo
     *        is asked for further up in the form
     */
    public function saveSubmitted(Request $request, null|string $puzzleId, string $playerId, null|string $addedPuzzleId = null): void
    {
        if ($this->isEnabled() === false || $puzzleId === null || $addedPuzzleId !== null) {
            return;
        }

        $sent = self::sent($request);
        $token = $sent['token'] ?? '';

        if ($token === '' && ($sent['left_out'] ?? '') !== '1') {
            return;
        }

        try {
            if ($token === '') {
                $this->tell($request, 'result_photos.box.flash.not_sent');

                return;
            }

            $suggestionId = self::suggestionId($sent);

            // The same form sent again
            if ($this->isFiled($suggestionId)) {
                return;
            }

            if ($this->isAskedFor($puzzleId) === false) {
                $this->tell($request, 'result_photos.box.not_needed');

                return;
            }

            $photo = $this->photoOf($token, $playerId);

            if ($photo === null) {
                $this->tell($request, 'result_photos.box.flash.not_sent');

                return;
            }

            try {
                $this->suggest($puzzleId, $playerId, $suggestionId, $photo);
            } finally {
                if (is_file($photo->getPathname())) {
                    unlink($photo->getPathname());
                }
            }
        } catch (\Throwable $exception) {
            $this->failed($request, $puzzleId, $exception);
        }
    }

    /**
     * Everything else goes as the puzzle has it, so nothing but the picture of the box is suggested
     */
    private function suggest(string $puzzleId, string $playerId, string $suggestionId, UploadedFile $photo): void
    {
        $record = $this->getPuzzleRecord->byId($puzzleId) ?? throw new \LogicException('A result was saved on a puzzle that is not there.');

        $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: Uuid::uuid7()->toString(),
            puzzleId: $puzzleId,
            reporterId: $playerId,
            proposedName: $record->name,
            proposedBrand: $record->manufacturerId,
            proposedPiecesCount: $record->piecesCount,
            proposedEans: EanList::fromStored($record->ean),
            proposedBrandCodes: BrandCodeList::fromStored($record->identificationNumber),
            proposedPhoto: null,
            originalAlternativeNames: $record->alternativeNames,
            originalNameLanguage: $record->nameLanguage,
            proposedBoxPhoto: $photo,
            boxChangeRequestId: $suggestionId,
        ));
    }

    /**
     * What the finished photo passes in the form - an upload straight to the storage could carry anything
     */
    private function photoOf(string $token, string $playerId): null|UploadedFile
    {
        $photo = $this->photoStash->restore($token, $playerId);

        if ($photo === null || count($this->validator->validate($photo, FinishedPuzzlePhoto::constraint())) > 0) {
            return null;
        }

        if (in_array($photo->getMimeType(), self::KEPT_AS_IT_IS, true)) {
            return $photo;
        }

        file_put_contents($photo->getPathname(), $this->imageOptimizer->toJpeg($photo->getPathname(), self::LONGER_SIDE, self::JPEG_QUALITY));

        return new UploadedFile($photo->getPathname(), 'box.jpg', 'image/jpeg', UPLOAD_ERR_OK, test: true);
    }

    private function isFiled(string $suggestionId): bool
    {
        try {
            $this->puzzleChangeRequestRepository->get($suggestionId);

            return true;
        } catch (PuzzleChangeRequestNotFound) {
            return false;
        }
    }

    private function failed(Request $request, string $puzzleId, \Throwable $exception): void
    {
        try {
            $cause = $exception instanceof HandlerFailedException ? $exception->getPrevious() ?? $exception : $exception;

            // Refused with a reason (too many wait, secret by now) is no fault of ours
            $this->logger->log($cause instanceof HttpExceptionInterface ? 'info' : 'warning', 'The photo of the box could not be sent with a saved result', [
                'puzzleId' => $puzzleId,
                'exception' => $exception,
            ]);

            if ($cause instanceof TooManyWaitingSuggestions) {
                $this->tell($request, 'puzzle_report.waiting.too_many', ['%count%' => TooManyWaitingSuggestions::MAX]);

                return;
            }

            $this->tell($request, 'result_photos.box.flash.not_sent');
        } catch (\Throwable) {
            // The result is saved - nothing about a box may get in its way
        }
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function tell(Request $request, string $key, array $parameters = []): void
    {
        $session = $request->hasSession() ? $request->getSession() : null;

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $this->translator->trans($key, $parameters));
        }
    }

    /**
     * @return array{token?: string, id?: string, left_out?: string}
     */
    private static function sent(Request $request): array
    {
        $values = $request->isMethod('POST') ? $request->request->all()[self::REQUEST_KEY] ?? null : null;
        $sent = [];

        foreach (['token', 'id', 'left_out'] as $name) {
            if (is_array($values) && is_string($values[$name] ?? null)) {
                $sent[$name] = $values[$name];
            }
        }

        // Only what the stash made up is looked up
        if (isset($sent['token']) && PhotoStash::isToken($sent['token']) === false) {
            $sent['token'] = '';
            $sent['left_out'] = '1';
        }

        return $sent;
    }

    /**
     * @param array{token?: string, id?: string, left_out?: string} $sent
     */
    private static function suggestionId(array $sent): string
    {
        $id = $sent['id'] ?? '';

        return Uuid::isValid($id) ? strtolower($id) : Uuid::uuid7()->toString();
    }
}
