<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Range;

/**
 * "Only a puzzle", "Only me" (docs/features/data-import/unlisted-puzzles.md "Added by hand"): only the name is needed - a
 * custom-made puzzle often has no brand, and nobody has to count its pieces.
 */
final class OwnPuzzleFormData
{
    #[Length(max: 200)]
    public null|string $name = null;

    public null|UploadedFile $photo = null;

    #[Range(min: 1, max: 99999)]
    public null|int $piecesCount = null;

    #[Length(max: 100)]
    public null|string $brand = null;
}
