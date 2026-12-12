<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Exception\ProblemExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A 409 of the competition management operations (docs/features/api/README.md "Competition management"): nothing was
 * changed and the problem's `type` (`/errors/<code>`) says why - a confirmation the website would have asked for is
 * missing (`confirmation_required`, `held_by_another_round`), the expected list of puzzles to reveal is not the one now
 * (`reveal_changed_meanwhile`), or the stopwatch refused (a RoundStopwatchRefusal value, e.g. `start_scheduled`,
 * `reveal_wider_at_scheduled_start`).
 */
final class CompetitionManagementConflict extends ConflictHttpException implements ProblemExceptionInterface
{
    public const string CONFIRMATION_REQUIRED = 'confirmation_required';
    public const string HELD_BY_ANOTHER_ROUND = 'held_by_another_round';
    public const string REVEAL_CHANGED_MEANWHILE = 'reveal_changed_meanwhile';
    public const string REVEAL_NOT_ALLOWED = 'reveal_not_allowed';

    public function __construct(
        public readonly string $reason,
        string $detail,
        null|\Throwable $previous = null,
    ) {
        parent::__construct($detail, $previous);
    }

    public function getType(): string
    {
        return '/errors/' . $this->reason;
    }

    public function getTitle(): string
    {
        return 'Nothing was changed';
    }

    public function getStatus(): int
    {
        return $this->getStatusCode();
    }

    public function getDetail(): string
    {
        return $this->getMessage();
    }

    public function getInstance(): null|string
    {
        return null;
    }
}
