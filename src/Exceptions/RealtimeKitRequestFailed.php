<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A call to Cloudflare RealtimeKit's REST API did not do what was asked (RealtimeKitApi): the app is not configured,
 * the API could not be reached, or it refused (`httpStatus`, Cloudflare's first error message). Never carries the API
 * token or a participant's key.
 */
final class RealtimeKitRequestFailed extends RuntimeException
{
    private function __construct(
        string $message,
        readonly public string $operation,
        readonly public null|int $httpStatus = null,
        null|Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function notConfigured(string $operation): self
    {
        return new self(sprintf('RealtimeKit %s: no app is configured (REALTIMEKIT_* is empty)', $operation), $operation);
    }

    public static function unreachable(string $operation, Throwable $previous): self
    {
        return new self(sprintf('RealtimeKit %s: the API could not be reached', $operation), $operation, null, $previous);
    }

    public static function refused(string $operation, int $httpStatus, string $reason): self
    {
        return new self(sprintf('RealtimeKit %s answered %d: %s', $operation, $httpStatus, $reason), $operation, $httpStatus);
    }

    public static function unexpected(string $operation): self
    {
        return new self(sprintf('RealtimeKit %s: the answer had no usable result', $operation), $operation);
    }

    /**
     * The meeting, participant or preset is not there - nothing to change
     */
    public function isNotFound(): bool
    {
        return $this->httpStatus === 404;
    }
}
