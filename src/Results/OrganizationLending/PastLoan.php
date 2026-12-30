<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OrganizationLending;

use DateTimeImmutable;

/**
 * One person had one puzzle of an organization, as its history tells it (Query\GetOrganizationLoanHistory). Everything about the
 * puzzle null = a competition keeps it secret from the viewer.
 */
readonly final class PastLoan
{
    public function __construct(
        public string $id,
        public string $puzzleId,
        public null|string $puzzleName,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        /** Null: private to the viewer, or nobody any more ($isFormer) */
        public null|string $borrowerName,
        /** The account is deleted, or the typed name was taken off the history on that person's wish */
        public bool $isFormer,
        /** The name was typed: whoever it is has no account that could be deleted */
        public bool $isTyped,
        /** This typed name has a puzzle of the organization right now, this one or another: the name stays until it is back */
        public bool $hasOneNow,
        /** Null: lent before the organization had the collection, its start is not in the history */
        public null|DateTimeImmutable $since,
        /** Null: still out ($isOut), or the return was never recorded for the organization */
        public null|DateTimeImmutable $until,
        public bool $isOut,
    ) {
    }

    public function isOneDay(): bool
    {
        return $this->since !== null && $this->since->format('Y-m-d') === $this->until?->format('Y-m-d');
    }
}
