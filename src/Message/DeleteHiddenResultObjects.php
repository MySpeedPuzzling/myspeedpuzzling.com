<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The private photo objects of a hidden result that was shown or deleted - after the commit, never in its way (async).
 */
readonly final class DeleteHiddenResultObjects
{
    /**
     * @param list<string> $paths every one under HiddenResultLimits::STORAGE_PREFIX
     */
    public function __construct(
        public array $paths,
    ) {
    }
}
