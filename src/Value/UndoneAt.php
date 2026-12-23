<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * A moment an Undo gives back (UndoOffer) - sent by the page, so anything that is not one is null.
 */
final class UndoneAt
{
    public const string FORMAT = 'Y-m-d H:i:s';

    public static function tryFrom(string $value): null|DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value);

        return $moment !== false && $moment->format(self::FORMAT) === $value ? $moment : null;
    }
}
