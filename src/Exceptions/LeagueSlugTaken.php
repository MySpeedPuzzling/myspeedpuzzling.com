<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Another league has this address already (slugs are unique over the whole site).
 */
final class LeagueSlugTaken extends ConflictHttpException
{
    public function __construct(
        readonly public string $slug,
    ) {
        parent::__construct(sprintf('The address "%s" is taken by another league.', $slug));
    }
}
