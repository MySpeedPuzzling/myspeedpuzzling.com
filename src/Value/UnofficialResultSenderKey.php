<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The secret a browser keeps after "Send your time" (UnofficialResultSenderCookie) - the row stores its hash only, so
 * the database never holds what finds and changes a guest's result
 */
final readonly class UnofficialResultSenderKey
{
    public static function hash(string $senderKey): string
    {
        return hash('sha256', 'unofficial-result:' . $senderKey);
    }
}
