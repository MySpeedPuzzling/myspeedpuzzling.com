<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * The form was sent again after its hidden result was saved (or already released): nothing new was created, the
 * caller answers as the first save did.
 */
final class HiddenResultAlreadySaved extends \Exception
{
    public function __construct(
        readonly public string $hiddenResultId,
        readonly public bool $alreadyReleased = false,
    ) {
        parent::__construct('This hidden result is already saved.');
    }
}
