<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ComparisonLineUpItem;

/**
 * Somebody who left a comparison line-up, as the page's Undo names them: the day and the id give back the place (the line-up is
 * sorted by both). Sent by the page, so anything that is not one is null.
 */
readonly final class ComparisonSubjectBack
{
    private const string BETWEEN = '|';

    public function __construct(
        public ComparisonSubjectRef $ref,
        public string $rowId,
        public DateTimeImmutable $addedAt,
    ) {
    }

    public static function of(ComparisonLineUpItem $item): self
    {
        return new self($item->ref, $item->rowId, $item->addedAt);
    }

    public static function tryFromField(string $value): null|self
    {
        $parts = explode(self::BETWEEN, $value);

        if (count($parts) !== 3) {
            return null;
        }

        $ref = ComparisonSubjectRef::tryFromString($parts[0]);
        $addedAt = UndoneAt::tryFrom($parts[2]);

        return $ref === null || $addedAt === null || Uuid::isValid($parts[1]) === false ? null : new self($ref, $parts[1], $addedAt);
    }

    public function toField(): string
    {
        return implode(self::BETWEEN, [$this->ref->toString(), $this->rowId, $this->addedAt->format(UndoneAt::FORMAT)]);
    }
}
