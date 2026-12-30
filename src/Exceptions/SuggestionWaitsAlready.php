<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\ProposedFieldValue;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Everything the player suggests waits for a moderator already - a second request would only be decided twice.
 * An HTTP exception, so UnwrapHttpExceptionMiddleware hands it to the controller as itself.
 */
final class SuggestionWaitsAlready extends ConflictHttpException
{
    /**
     * @param list<ProposedFieldValue> $values
     */
    public function __construct(
        readonly public array $values,
    ) {
        parent::__construct('Everything suggested waits for review already');
    }
}
