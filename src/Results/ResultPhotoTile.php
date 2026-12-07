<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One photo the add/edit form's photo row shows when it opens (docs/features/result-photos.md): a photo the result has
 * (`path`, the edit form) or one the PhotoStash keeps for a refused submit (`token` - uploaded in the background, or
 * kept from the form's own field).
 */
readonly final class ResultPhotoTile
{
    private function __construct(
        public null|string $path,
        public null|string $token,
        public bool $hasPreview,
    ) {
    }

    public static function stored(string $path): self
    {
        return new self($path, null, true);
    }

    public static function kept(string $token, bool $hasPreview): self
    {
        return new self(null, $token, $hasPreview);
    }

    public function isStored(): bool
    {
        return $this->path !== null;
    }
}
