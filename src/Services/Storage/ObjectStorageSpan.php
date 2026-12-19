<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Storage;

use Sentry\SentryBundle\Sentry;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use SpeedPuzzling\Web\Value\ObjectStorageOutcome;

/**
 * What one operation tells its span (ObjectStorageTracing). Without a sampled trace there is no span and every call is a
 * no-op; no call ever throws - the operation must not notice that it is being watched.
 */
final class ObjectStorageSpan
{
    private null|ObjectStorageOutcome $outcome = null;

    private null|string $error = null;

    private bool $outage = false;

    private null|int $bytes = null;

    public function __construct(
        private readonly null|Sentry $sentry = null,
        private readonly null|Span $span = null,
        private readonly null|Span $parent = null,
    ) {
    }

    public function outcome(ObjectStorageOutcome $outcome): void
    {
        $this->outcome = $outcome;
    }

    /**
     * The storage did not do it, whatever the caller gets instead. Only the class of the innermost exception is kept:
     * Flysystem's and AsyncAws' messages carry the object's path and URL.
     */
    public function storageFailed(\Throwable $exception): void
    {
        if ($this->error !== null) {
            return;
        }

        $this->outage = ObjectStorageFailure::isOutage($exception);

        while ($exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        $class = get_debug_type($exception);
        $this->error = substr($class, (int) strrpos('\\' . $class, '\\'));
    }

    /**
     * It failed for another reason than an answer like "no such object"
     */
    public function hadOutage(): bool
    {
        return $this->outage;
    }

    /**
     * @param string|resource|int|null $contents
     */
    public function bytes(mixed $contents): void
    {
        if ($this->span === null) {
            return;
        }

        if (is_string($contents)) {
            $this->bytes = strlen($contents);
        } elseif (is_int($contents)) {
            $this->bytes = $contents;
        } elseif (is_resource($contents)) {
            $this->bytes = (@fstat($contents) ?: [])['size'] ?? null;
        }
    }

    public function finish(): void
    {
        if ($this->span === null) {
            return;
        }

        try {
            $outcome = $this->outcome ?? ($this->error === null ? ObjectStorageOutcome::Ok : ObjectStorageOutcome::Failed);

            $this->span->setData(array_filter([
                'storage.outcome' => $outcome->value,
                'storage.error' => $this->error,
                'storage.bytes' => $this->bytes,
            ], static fn (mixed $value): bool => $value !== null));
            $this->span->setStatus($this->error === null ? SpanStatus::ok() : SpanStatus::internalError());
            $this->span->finish();
        } catch (\Throwable) {
            // A trace is never worth a failed operation
        }

        try {
            $this->sentry?->setSpan($this->parent);
        } catch (\Throwable) {
        }
    }
}
