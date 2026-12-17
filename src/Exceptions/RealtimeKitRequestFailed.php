<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use RuntimeException;

/**
 * A call to Cloudflare RealtimeKit's REST API did not do what was asked (RealtimeKitApi): the app is not configured,
 * the API could not be reached, or it refused (`httpStatus`, Cloudflare's first error message) - or it was not even
 * called: somebody else is making the same room or participant right now (busy()), or a call failed a moment ago
 * (paused()). Never carries the API token, a participant's key or our account and app ids - so never the HTTP client's
 * own exception either: its message and its trace hold the URL (RealtimeKitApi).
 */
final class RealtimeKitRequestFailed extends RuntimeException
{
    private function __construct(
        string $message,
        readonly public string $operation,
        readonly public null|int $httpStatus = null,
        // Nothing new is wrong: another request works on it, or its failure was logged a moment ago
        readonly public bool $isRoutine = false,
        readonly public bool $isUnreachable = false,
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(string $operation): self
    {
        return new self(sprintf('RealtimeKit %s: no app is configured (REALTIMEKIT_* is empty)', $operation), $operation);
    }

    /**
     * @param string $reason what the HTTP client said, without our ids (RealtimeKitSettings::withoutIds())
     */
    public static function unreachable(string $operation, string $reason): self
    {
        return new self(sprintf('RealtimeKit %s: the API could not be reached (%s)', $operation, $reason), $operation, isUnreachable: true);
    }

    public static function busy(string $operation): self
    {
        return new self(sprintf('RealtimeKit %s: another request is doing the same right now', $operation), $operation, isRoutine: true);
    }

    public static function paused(string $operation): self
    {
        return new self(sprintf('RealtimeKit %s: not asked, it failed a moment ago', $operation), $operation, isRoutine: true);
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

    /**
     * Not about this meeting or person: the next call would fail the same way (no answer, a refused token, too many
     * requests)
     */
    public function concernsEveryCall(): bool
    {
        return $this->isUnreachable || in_array($this->httpStatus, [401, 403, 429], true);
    }
}
