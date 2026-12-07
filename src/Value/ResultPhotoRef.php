<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\ResultPhoto;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;

/**
 * One photo of a result's photo row as the add/edit form sends it (`result_photos[]`, docs/features/result-photos.md
 * §3), in the order the player put them - the first is the cover:
 *
 * - `form` - the photo the form's own field carried (`finishedPuzzlesPhoto`: its token or its file), stored as the
 *   cover by the form's unchanged handler; only ever first
 * - `upload:<token>` - a photo uploaded in the background into the PhotoStash (DirectPhotoUpload)
 * - `stored:<path>` - a photo the result has already (the edit form): its cover or one of its other photos
 *
 * What a ref names is checked by the handlers against the result itself - a path of anything else is left out.
 */
readonly final class ResultPhotoRef
{
    public const string INPUT = 'result_photos';
    // Sent with every form that shows the photo row: without it the request says nothing about the photos
    public const string PRESENT_INPUT = 'result_photos_present';
    // Photos the browser could not upload in the background and left out (never sent with the form)
    public const string LEFT_OUT_INPUT = 'result_photos_left_out';

    private const int MAX_PATH_LENGTH = 255;

    private function __construct(
        public ResultPhotoRefKind $kind,
        public null|string $value = null,
    ) {
    }

    public static function form(): self
    {
        return new self(ResultPhotoRefKind::Form);
    }

    public static function upload(string $token): self
    {
        return new self(ResultPhotoRefKind::Upload, $token);
    }

    public static function stored(string $path): self
    {
        return new self(ResultPhotoRefKind::Stored, $path);
    }

    public static function tryFrom(string $ref): null|self
    {
        if ($ref === 'form') {
            return self::form();
        }

        if (str_starts_with($ref, 'upload:')) {
            $token = substr($ref, 7);

            return PhotoStash::isToken($token) ? self::upload($token) : null;
        }

        if (str_starts_with($ref, 'stored:')) {
            $path = substr($ref, 7);

            // A storage key as the result rows hold them - nothing else is ever looked up
            if ($path === '' || strlen($path) > self::MAX_PATH_LENGTH || preg_match('#^[A-Za-z0-9/_.\-]+$#', $path) !== 1 || str_contains($path, '..')) {
                return null;
            }

            return self::stored($path);
        }

        return null;
    }

    /**
     * The refs of a submit, in order: anything that is not a known ref is left out, `form` only counts first, the same
     * photo twice counts once, at most ResultPhoto::MAX_PHOTOS. Null when the form did not show the photo row.
     *
     * @param array<mixed> $submitted the request's parameters
     * @return null|list<self>
     */
    public static function listFrom(array $submitted): null|array
    {
        if (($submitted[self::PRESENT_INPUT] ?? null) !== '1') {
            return null;
        }

        $values = $submitted[self::INPUT] ?? [];
        $refs = [];
        $seen = [];

        foreach (is_array($values) ? $values : [] as $value) {
            if (is_string($value) === false) {
                continue;
            }

            $ref = self::tryFrom($value);

            if ($ref === null || ($ref->kind === ResultPhotoRefKind::Form && $refs !== [])) {
                continue;
            }

            if (isset($seen[$ref->toString()])) {
                continue;
            }

            $seen[$ref->toString()] = true;
            $refs[] = $ref;

            if (count($refs) >= ResultPhoto::MAX_PHOTOS) {
                break;
            }
        }

        return $refs;
    }

    /**
     * @param array<mixed> $submitted the request's parameters
     */
    public static function leftOutFrom(array $submitted): int
    {
        $value = $submitted[self::LEFT_OUT_INPUT] ?? null;

        return is_string($value) && preg_match('/^[0-9]{1,2}$/', $value) === 1 ? min((int) $value, ResultPhoto::MAX_PHOTOS) : 0;
    }

    public function toString(): string
    {
        return match ($this->kind) {
            ResultPhotoRefKind::Form => 'form',
            ResultPhotoRefKind::Upload => 'upload:' . $this->value,
            ResultPhotoRefKind::Stored => 'stored:' . $this->value,
        };
    }
}
