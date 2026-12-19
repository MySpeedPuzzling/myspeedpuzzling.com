<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Storage;

use Sentry\SentryBundle\Sentry;
use Sentry\Tracing\SpanContext;
use SpeedPuzzling\Web\Value\ObjectStorageOperation;
use SpeedPuzzling\Web\Value\ObjectStorageOutcome;

/**
 * One span (op `object_storage`) in the Sentry trace per operation on the object storage, from the first attempt to the
 * last byte - docs/features/tracing.md. The S3 client has an HTTP client of its own that nothing traces, so a save that
 * waited two 3-second timeouts for the storage used to show only unexplained seconds.
 *
 * - The operation runs exactly once, outside of everything tracing does: a failure in tracing is swallowed, the
 *   operation's own result or exception goes to the caller untouched.
 * - Not Sentry\trace(): that runs the work in a scope of its own and drops it afterwards, and with it the breadcrumbs of
 *   the warnings FailoverS3Adapter logs.
 * - A span says what kind of file it was, never which one: object keys hold player ids and (in the root of the bucket)
 *   names of puzzles that may still be secret.
 */
final readonly class ObjectStorageTracing
{
    public const string OP = 'object_storage';

    /**
     * First folders of the bucket. Anything else is OTHER - never the folder's own name, it could be anything.
     */
    private const array KINDS = [
        'artists',
        'avatars',
        'competition-displays',
        'competition-pages',
        'competitions',
        'online',
        'organizations',
        'originals',
        'players',
        'private',
        'tmp-imports',
        'tmp-uploads',
    ];

    private const string ROOT = 'root';
    private const string OTHER = 'other';

    public function __construct(
        private Sentry $sentry,
    ) {
    }

    /**
     * @template T
     * @param \Closure(ObjectStorageSpan): T $work
     * @return T
     */
    public function trace(ObjectStorageOperation $operation, null|string $path, \Closure $work): mixed
    {
        $span = $this->start($operation, $path);

        try {
            return $work($span);
        } catch (\Throwable $exception) {
            $span->storageFailed($exception);
            $span->outcome(ObjectStorageOutcome::Failed);

            throw $exception;
        } finally {
            $span->finish();
        }
    }

    private function start(ObjectStorageOperation $operation, null|string $path): ObjectStorageSpan
    {
        try {
            $parent = $this->sentry->getSpan();

            if ($parent === null || $parent->getSampled() !== true) {
                return new ObjectStorageSpan();
            }

            $data = ['storage.operation' => $operation->value];

            if ($path !== null) {
                $data['storage.kind'] = self::kind($path);
            }

            $span = $parent->startChild(
                SpanContext::make()
                    ->setOp(self::OP)
                    ->setOrigin('manual.object_storage')
                    ->setDescription($operation->value)
                    ->setData($data),
            );
            $this->sentry->setSpan($span);

            return new ObjectStorageSpan($this->sentry, $span, $parent);
        } catch (\Throwable) {
            return new ObjectStorageSpan();
        }
    }

    private static function kind(string $path): string
    {
        $folder = strstr(ltrim($path, '/'), '/', before_needle: true);

        // A puzzle's picture has no folder
        if ($folder === false) {
            return self::ROOT;
        }

        return in_array($folder, self::KINDS, true) ? $folder : self::OTHER;
    }
}
