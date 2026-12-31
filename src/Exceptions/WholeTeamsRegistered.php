<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A setting that says what a registered pair or team is - its size, the kind of round, that one person registers it, that
 * people choose their rounds - cannot change while somebody has a place in the round or waits for one. Thrown before anything
 * changed.
 */
final class WholeTeamsRegistered extends ConflictHttpException
{
    /**
     * @param non-empty-list<string> $roundNames
     */
    public function __construct(
        public readonly array $roundNames,
    ) {
        parent::__construct('Somebody is registered in: ' . implode(', ', $roundNames));
    }
}
