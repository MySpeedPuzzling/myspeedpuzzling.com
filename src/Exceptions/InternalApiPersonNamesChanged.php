<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The places a name stands in are not those that were listed (docs/features/internal-api.md "A person's name"): nothing was
 * hidden or deleted there. Look for the name again and show the new list. The message never says the name.
 */
final class InternalApiPersonNamesChanged extends ConflictHttpException implements InternalApiErrorCode
{
    public function __construct(string $written = 'Nothing was written.')
    {
        parent::__construct('The places of this name changed since they were listed - look for it again. ' . $written);
    }

    public function internalApiErrorCode(): string
    {
        return 'changed_meanwhile';
    }
}
