<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * Data that claims to be signed by Apple failed AppStoreSignedDataVerifier - forged, tampered, signed for another app
 * or environment. Anyone can POST to the notification URL, so this is routine (info), never an incident.
 */
final class InvalidAppStoreSignedData extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $wrongApp = false,
        null|\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
