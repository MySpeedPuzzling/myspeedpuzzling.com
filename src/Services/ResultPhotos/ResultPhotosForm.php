<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPhotos;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\SetResultPhotosPublic;
use SpeedPuzzling\Web\Message\StoreResultPhotos;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\ResultPhotosFormState;
use SpeedPuzzling\Web\Results\ResultPhotosOutcome;
use SpeedPuzzling\Web\Results\ResultPhotoTile;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Value\ResultPhotoRef;
use SpeedPuzzling\Web\Value\ResultPhotoRefKind;
use SpeedPuzzling\Web\Value\StashedPhoto;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Up to 5 photos per result in the add/edit-time form (docs/features/result-photos.md). The form is the most important
 * one of the app, so everything here is beside it and nothing here can stop it:
 *
 * - photo 1, the cover, still travels in the form's own field (`finishedPuzzlesPhoto`) and is stored by its unchanged
 *   handlers when the form adds a result; the photo row (`result_photos[]`, ResultPhotoRef) is plain inputs next to the
 *   Symfony form, never its children - nothing in it can make the form invalid;
 * - photos 2-5 come only through the background upload (PhotoStash tokens), never with the form;
 * - they are saved after the result is saved, as a step of its own that never throws (StoreResultPhotos): a photo that
 *   cannot be kept is left out and the player is told on the next page, any other failure is logged and told;
 * - the same form sent again (the automatic resend) stores nothing twice;
 * - the kill switch `RESULT_PHOTOS` (docs/features/feature_flags.md) - and `DIRECT_PHOTO_UPLOADS`, without which photos
 *   2-5 could not travel - turn the row off: the form is the single photo field it always was. What is saved stays
 *   shown.
 */
readonly final class ResultPhotosForm
{
    public function __construct(
        private PhotoStash $photoStash,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire(param: 'resultPhotos')]
        private bool $enabled,
        #[Autowire(param: 'directPhotoUploads')]
        private bool $directPhotoUploads,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->directPhotoUploads;
    }

    /**
     * The row as the form opens - null while switched off, and whenever anything goes wrong (the form then shows the
     * single photo field it always had).
     *
     * @param array<string, StashedPhoto> $keptPhotos FormPhotoStash::keep() of this request - the cover of a refused submit
     * @param null|string $coverPath the edited result's cover (null on the add form)
     * @param list<string> $extraPaths the edited result's photos 2-5, in order
     * @param null|bool $public the "Show to others" switch as it opens - null = not shown (only the player who added the
     *        result owns it); a refused submit keeps what the player chose
     */
    public function forForm(
        Request $request,
        string $playerId,
        array $keptPhotos,
        bool $editing,
        null|string $coverPath = null,
        array $extraPaths = [],
        null|bool $public = null,
    ): null|ResultPhotosFormState {
        if ($this->isEnabled() === false) {
            return null;
        }

        if ($public !== null && $request->isMethod('POST')) {
            $public = self::publicFrom($request) ?? $public;
        }

        try {
            $stored = array_values(array_filter([$coverPath, ...$extraPaths], static fn (null|string $path): bool => $path !== null));
            $refs = $request->isMethod('POST') ? ResultPhotoRef::listFrom($request->request->all()) : null;

            if ($refs === null) {
                $tiles = array_map(ResultPhotoTile::stored(...), $stored);
                $kept = $keptPhotos['finishedPuzzlesPhoto'] ?? null;

                // A refused submit without the row (no script): the photo of the form's own field, kept as always - it
                // replaces the cover, like the form would have
                if ($kept !== null) {
                    $tiles = [ResultPhotoTile::kept($kept->token, $kept->hasPreview), ...array_slice($tiles, 1)];
                }

                return new ResultPhotosFormState($tiles, $editing, public: $public);
            }

            // A refused submit: the row as the player left it
            $tiles = [];
            $lost = 0;

            foreach ($refs as $index => $ref) {
                $tile = match ($ref->kind) {
                    ResultPhotoRefKind::Form => $index === 0 && isset($keptPhotos['finishedPuzzlesPhoto'])
                        ? ResultPhotoTile::kept($keptPhotos['finishedPuzzlesPhoto']->token, $keptPhotos['finishedPuzzlesPhoto']->hasPreview)
                        : null,
                    ResultPhotoRefKind::Stored => in_array($ref->value, $stored, true) ? ResultPhotoTile::stored((string) $ref->value) : null,
                    ResultPhotoRefKind::Upload => $this->keptUpload((string) $ref->value, $playerId),
                };

                if ($tile === null) {
                    if ($ref->kind === ResultPhotoRefKind::Upload) {
                        $lost++;
                    }

                    continue;
                }

                $tiles[] = $tile;
            }

            return new ResultPhotosFormState($tiles, $editing, $lost, public: $public);
        } catch (\Throwable $exception) {
            $this->logger->warning('The photo row of the add/edit form could not be prepared - the single photo field is shown', [
                'exception' => $exception,
            ]);

            return null;
        }
    }

    /**
     * The edited result's cover before the form saves - a photo the form's own field replaces as the cover can still be
     * kept as another photo. Null unless the request carries the photo row; never throws.
     *
     * @return null|array{path: string, metadata: null|array<mixed>}
     */
    public function coverBeforeEdit(Request $request, string $solvingTimeId): null|array
    {
        if ($this->isEnabled() === false || ResultPhotoRef::listFrom($request->request->all()) === null) {
            return null;
        }

        try {
            $solvingTime = $this->puzzleSolvingTimeRepository->get($solvingTimeId);

            if ($solvingTime->finishedPuzzlePhoto === null) {
                return null;
            }

            return ['path' => $solvingTime->finishedPuzzlePhoto, 'metadata' => $solvingTime->finishedPuzzlePhotoUploadMetadata];
        } catch (\Throwable $exception) {
            $this->logger->warning('The cover of an edited result could not be read before the save', [
                'exception' => $exception,
            ]);

            return null;
        }
    }

    /**
     * After the result is saved - also when the form was sent again and answered with the saved result (nothing is
     * stored twice). Never throws; the caller has built its answer before.
     *
     * @param bool $newResult the add form: a new result has no photos to keep or remove, so a row of the cover alone
     *        costs nothing
     * @param null|array{path: string, metadata: null|array<mixed>} $coverBefore coverBeforeEdit()
     * @param bool $offLeavesUndecided the edited result had photos and no "Show to others" decision before this edit:
     *        the switch opened off for that reason only, so "off" writes nothing (SetResultPhotosPublic)
     */
    public function saveSubmitted(
        Request $request,
        string $solvingTimeId,
        string $playerId,
        bool $newResult,
        null|array $coverBefore = null,
        bool $offLeavesUndecided = false,
    ): void {
        if ($this->isEnabled() === false) {
            return;
        }

        $warnings = $this->saveSubmittedValues(
            $request->request->all(),
            $solvingTimeId,
            $playerId,
            $newResult,
            $coverBefore,
            $offLeavesUndecided,
        );

        foreach ($warnings as $warning) {
            $this->flash($request, $warning);
        }
    }

    /**
     * saveSubmitted() without a request - the parameters the form would send (`result_photos[]`,
     * `result_photos_present`, `result_photos_left_out`, `result_photos_public`). A hidden result's release replays
     * its photo row through here (docs/features/hidden-results.md §5). Never throws.
     *
     * @param array<mixed> $submitted
     * @param null|array{path: string, metadata: null|array<mixed>} $coverBefore
     * @return list<string> what the player must be told, in order (translated)
     */
    public function saveSubmittedValues(
        array $submitted,
        string $solvingTimeId,
        string $playerId,
        bool $newResult,
        null|array $coverBefore = null,
        bool $offLeavesUndecided = false,
    ): array {
        if ($this->isEnabled() === false) {
            return [];
        }

        $warnings = [];
        $public = self::publicFromValues($submitted);

        // "Off" goes first, before the slow photos: whatever happens to them, a photo the player hid is hidden
        if ($public === false) {
            $this->savePublic($warnings, $solvingTimeId, $playerId, false, $offLeavesUndecided);
        }

        try {
            $refs = ResultPhotoRef::listFrom($submitted);

            if ($refs === null) {
                $this->savePublic($warnings, $solvingTimeId, $playerId, $public, $offLeavesUndecided);

                return $warnings;
            }

            $leftOut = ResultPhotoRef::leftOutFrom($submitted);
            $onlyTheForm = array_filter($refs, static fn (ResultPhotoRef $ref): bool => $ref->kind !== ResultPhotoRefKind::Form) === [];
            $notSaved = 0;

            if ($newResult === false || $onlyTheForm === false) {
                $envelope = $this->messageBus->dispatch(new StoreResultPhotos(
                    solvingTimeId: $solvingTimeId,
                    playerId: $playerId,
                    refs: array_map(static fn (ResultPhotoRef $ref): string => $ref->toString(), $refs),
                    coverBefore: $coverBefore,
                ));

                $outcome = $envelope->last(HandledStamp::class)?->getResult();
                $notSaved = $outcome instanceof ResultPhotosOutcome ? $outcome->notSaved : 0;
            }

            // "On" (and "off" once more) after the photos: a row is kept only for a result that has a photo by now
            $this->savePublic($warnings, $solvingTimeId, $playerId, $public, $offLeavesUndecided);

            if ($notSaved + $leftOut > 0) {
                $warnings[] = $this->translator->trans('result_photos.flash.not_saved', ['%count%' => $notSaved + $leftOut]);
            }
        } catch (\Throwable $exception) {
            $this->savePublic($warnings, $solvingTimeId, $playerId, $public, $offLeavesUndecided);

            try {
                $this->logger->warning('Photos of a saved result could not be saved', [
                    'solving_time_id' => $solvingTimeId,
                    'exception' => $exception,
                ]);

                $warnings[] = $this->translator->trans('result_photos.flash.save_failed');
            } catch (\Throwable) {
                // The result is saved - nothing about its other photos may get in its way
            }
        }

        return $warnings;
    }

    /**
     * The "Show to others" switch of the row: `result_photos_public` = 0 / 1, written by the row's template (a hidden 0
     * before the checkbox, so an unticked switch still says "off"). Absent = nothing to change (the kill switch, a
     * teammate's edit form, an old page).
     */
    public static function publicFrom(Request $request): null|bool
    {
        return self::publicFromValues($request->request->all());
    }

    /**
     * @param array<mixed> $submitted
     */
    public static function publicFromValues(array $submitted): null|bool
    {
        $value = $submitted['result_photos_public'] ?? null;

        return match ($value) {
            '1' => true,
            '0' => false,
            default => null,
        };
    }

    /**
     * Never throws - the result is saved. A switch that could not be saved is told: the player must know their photos
     * are not as they chose (an "off" that did not happen above all).
     *
     * @param list<string> $warnings
     */
    private function savePublic(array &$warnings, string $solvingTimeId, string $playerId, null|bool $public, bool $offLeavesUndecided): void
    {
        if ($public === null) {
            return;
        }

        try {
            $this->messageBus->dispatch(new SetResultPhotosPublic($solvingTimeId, $playerId, $public, $offLeavesUndecided));
        } catch (\Throwable $exception) {
            try {
                $this->logger->warning('"Show to others" of a saved result could not be saved', [
                    'solving_time_id' => $solvingTimeId,
                    'public' => $public,
                    'exception' => $exception,
                ]);

                $warnings[] = $this->translator->trans('result_photos.flash.switch_failed');
            } catch (\Throwable) {
                // The result is saved - nothing about its photos may get in its way
            }
        }
    }

    private function keptUpload(string $token, string $playerId): null|ResultPhotoTile
    {
        $photo = $this->photoStash->describe($token, $playerId);

        if ($photo === null) {
            return null;
        }

        // Uploaded in the background: no preview until a refused form shows it - made now, from the photo itself
        if ($photo->hasPreview === false) {
            $file = $this->photoStash->restore($token, $playerId);

            if ($file === null) {
                // Only the storage does not answer: the photo stays in the row, without a picture
                return $this->photoStash->isUnreachable($token) ? ResultPhotoTile::kept($token, false) : null;
            }

            $photo = $this->photoStash->addPreview($token, $playerId, $file) ?? $photo;
        }

        return ResultPhotoTile::kept($token, $photo->hasPreview);
    }

    private function flash(Request $request, string $message): void
    {
        if ($request->hasSession() === false) {
            return;
        }

        $session = $request->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $message);
        }
    }
}
