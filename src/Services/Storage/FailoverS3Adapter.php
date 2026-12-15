<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Storage;

use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\UploadFailureCollector;
use SpeedPuzzling\Web\Value\ObjectStorageOperation;
use SpeedPuzzling\Web\Value\ObjectStorageOutcome;

/**
 * Wraps the real S3 adapter so an object-storage outage never breaks a user
 * flow: failed writes land in the local UploadSpool (drained back to S3 by
 * the myspeedpuzzling:upload-spooled-files cron), failed deletes are queued,
 * and reads fall back to spooled payloads.
 *
 * What the spool can not help with reaches the caller as Flysystem's own exception,
 * the original one as its previous - so `catch (FilesystemException)` is enough
 * everywhere. AsyncAwsS3Adapter leaks others: a body that stops halfway is the HTTP
 * client's TransportException, a timeout of fileExists() AsyncAws' NetworkException.
 * A bug (\TypeError, \LogicException) is never disguised as a storage failure.
 *
 * One web request waits for a failing storage only so long, all its operations
 * together (ObjectStoragePatience).
 *
 * Every operation is a span in the Sentry trace (ObjectStorageTracing) that says
 * how it ended for the caller. Only listContents() is not: it is a generator that
 * asks for its pages while the caller works through them.
 */
final readonly class FailoverS3Adapter implements FilesystemAdapter
{
    public function __construct(
        private FilesystemAdapter $inner,
        private UploadSpool $spool,
        private UploadFailureCollector $collector,
        private LoggerInterface $logger,
        private ObjectStorageTracing $tracing,
        private ObjectStoragePatience $patience,
    ) {
    }

    public function fileExists(string $path): bool
    {
        return $this->operation(ObjectStorageOperation::Exists, $path, function (ObjectStorageSpan $span) use ($path): bool {
            try {
                if ($this->inner->fileExists($path)) {
                    return true;
                }
            } catch (\Throwable $exception) {
                // S3 unreachable - a spooled pending write still counts as existing
                $span->storageFailed($exception);
            }

            $spooled = $this->spool->hasPayload($path);

            if ($spooled) {
                $span->outcome(ObjectStorageOutcome::ServedFromSpool);
            }

            return $spooled;
        }, static fn (\Throwable $exception): FilesystemException => UnableToCheckFileExistence::forLocation($path, $exception));
    }

    public function directoryExists(string $path): bool
    {
        return $this->operation(ObjectStorageOperation::Exists, $path, function () use ($path): bool {
            return $this->inner->directoryExists($path);
        }, static fn (\Throwable $exception): FilesystemException => UnableToCheckDirectoryExistence::forLocation($path, $exception));
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->operation(ObjectStorageOperation::Write, $path, function (ObjectStorageSpan $span) use ($path, $contents, $config): void {
            $span->bytes($contents);

            try {
                $this->inner->write($path, $contents, $config);
                $this->spool->resolve($path);
            } catch (\Throwable $exception) {
                $span->storageFailed($exception);
                $this->spoolFailedWrite($path, $contents, $exception);
                $span->outcome(ObjectStorageOutcome::Spooled);
            }
        }, static fn (\Throwable $exception): FilesystemException => UnableToWriteFile::atLocation($path, $exception->getMessage(), $exception));
    }

    /**
     * @param resource $contents
     */
    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->operation(ObjectStorageOperation::WriteStream, $path, function (ObjectStorageSpan $span) use ($path, $contents, $config): void {
            $contents = $this->ensureSeekable($contents);
            $position = ftell($contents);
            $span->bytes($contents);

            try {
                $this->inner->writeStream($path, $contents, $config);
                // A stale spooled payload must never overwrite this fresh object later
                $this->spool->resolve($path);
            } catch (\Throwable $exception) {
                // The failed S3 attempt consumed (part of) the stream
                if ($position !== false) {
                    fseek($contents, $position);
                }

                $span->storageFailed($exception);
                $this->spoolFailedWrite($path, $contents, $exception);
                $span->outcome(ObjectStorageOutcome::Spooled);
            }
        }, static fn (\Throwable $exception): FilesystemException => UnableToWriteFile::atLocation($path, $exception->getMessage(), $exception));
    }

    public function read(string $path): string
    {
        return $this->operation(ObjectStorageOperation::Read, $path, function (ObjectStorageSpan $span) use ($path): string {
            try {
                $contents = $this->inner->read($path);
                $span->bytes($contents);

                return $contents;
            } catch (\Throwable $exception) {
                $span->storageFailed($exception);

                if ($this->spool->hasPayload($path)) {
                    $span->outcome(ObjectStorageOutcome::ServedFromSpool);

                    return $this->spool->readPayload($path);
                }

                throw $exception;
            }
        }, static fn (\Throwable $exception): FilesystemException => UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception));
    }

    public function readStream(string $path)
    {
        return $this->operation(ObjectStorageOperation::ReadStream, $path, function (ObjectStorageSpan $span) use ($path) {
            try {
                // AsyncAws reads the whole body before it hands over the stream: the download is inside the span
                $stream = $this->inner->readStream($path);
                $span->bytes($stream);

                return $stream;
            } catch (\Throwable $exception) {
                $span->storageFailed($exception);

                if ($this->spool->hasPayload($path)) {
                    $span->outcome(ObjectStorageOutcome::ServedFromSpool);

                    return $this->spool->readPayloadStream($path);
                }

                throw $exception;
            }
        }, static fn (\Throwable $exception): FilesystemException => UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception));
    }

    public function delete(string $path): void
    {
        $this->operation(ObjectStorageOperation::Delete, $path, function (ObjectStorageSpan $span) use ($path): void {
            try {
                $this->inner->delete($path);
                // A spooled pending write must not resurrect the deleted file
                $this->spool->resolve($path);
            } catch (\Throwable $exception) {
                $span->storageFailed($exception);
                $this->spool->spoolDelete($path, $this->describeError($exception));
                $span->outcome(ObjectStorageOutcome::Spooled);

                // Warning, not error: the drain retries it, and alerts at error level
                // itself once the backlog stops draining (UploadSpoolProcessor)
                $this->logger->warning('Object storage delete failed - queued for automatic retry', [
                    'exception' => $exception,
                    'path' => $path,
                ]);
            }
        }, static fn (\Throwable $exception): FilesystemException => UnableToDeleteFile::atLocation($path, $exception->getMessage(), $exception));
    }

    public function deleteDirectory(string $path): void
    {
        $this->operation(ObjectStorageOperation::DeleteMany, $path, function () use ($path): void {
            $this->inner->deleteDirectory($path);
        }, static fn (\Throwable $exception): FilesystemException => UnableToDeleteDirectory::atLocation($path, $exception->getMessage(), $exception));
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->operation(ObjectStorageOperation::CreateDirectory, $path, function () use ($path, $config): void {
            $this->inner->createDirectory($path, $config);
        }, static fn (\Throwable $exception): FilesystemException => UnableToCreateDirectory::dueToFailure($path, $exception));
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->operation(ObjectStorageOperation::Visibility, $path, function () use ($path, $visibility): void {
            $this->inner->setVisibility($path, $visibility);
        }, static fn (\Throwable $exception): FilesystemException => UnableToSetVisibility::atLocation($path, $exception->getMessage(), $exception));
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->operation(ObjectStorageOperation::Visibility, $path, function () use ($path): FileAttributes {
            return $this->inner->visibility($path);
        }, static fn (\Throwable $exception): FilesystemException => UnableToRetrieveMetadata::visibility($path, $exception->getMessage(), $exception));
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->operation(ObjectStorageOperation::Metadata, $path, function (ObjectStorageSpan $span) use ($path): FileAttributes {
            try {
                return $this->inner->mimeType($path);
            } catch (\Throwable $exception) {
                $span->storageFailed($exception);

                if ($this->spool->hasPayload($path)) {
                    $span->outcome(ObjectStorageOutcome::ServedFromSpool);

                    return new FileAttributes($path, mimeType: $this->spool->payloadMimeType($path));
                }

                throw $exception;
            }
        }, static fn (\Throwable $exception): FilesystemException => UnableToRetrieveMetadata::mimeType($path, $exception->getMessage(), $exception));
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->operation(ObjectStorageOperation::Metadata, $path, function (ObjectStorageSpan $span) use ($path): FileAttributes {
            try {
                return $this->inner->lastModified($path);
            } catch (\Throwable $exception) {
                $span->storageFailed($exception);

                if ($this->spool->hasPayload($path)) {
                    $span->outcome(ObjectStorageOutcome::ServedFromSpool);

                    return new FileAttributes($path, lastModified: $this->spool->payloadLastModified($path));
                }

                throw $exception;
            }
        }, static fn (\Throwable $exception): FilesystemException => UnableToRetrieveMetadata::lastModified($path, $exception->getMessage(), $exception));
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->operation(ObjectStorageOperation::Metadata, $path, function (ObjectStorageSpan $span) use ($path): FileAttributes {
            try {
                return $this->inner->fileSize($path);
            } catch (\Throwable $exception) {
                $span->storageFailed($exception);

                if ($this->spool->hasPayload($path)) {
                    $span->outcome(ObjectStorageOutcome::ServedFromSpool);

                    return new FileAttributes($path, fileSize: $this->spool->payloadFileSize($path));
                }

                throw $exception;
            }
        }, static fn (\Throwable $exception): FilesystemException => UnableToRetrieveMetadata::fileSize($path, $exception->getMessage(), $exception));
    }

    public function listContents(string $path, bool $deep): iterable
    {
        return $this->inner->listContents($path, $deep);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->operation(ObjectStorageOperation::Move, $destination, function () use ($source, $destination, $config): void {
            $this->inner->move($source, $destination, self::withoutRetainedVisibility($config));
        }, static fn (\Throwable $exception): FilesystemException => UnableToMoveFile::fromLocationTo($source, $destination, $exception));
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->operation(ObjectStorageOperation::Copy, $destination, function (ObjectStorageSpan $span) use ($source, $destination, $config): void {
            try {
                $this->inner->copy($source, $destination, self::withoutRetainedVisibility($config));
            } catch (\Throwable $exception) {
                $span->storageFailed($exception);

                try {
                    // Source may only exist in the spool; destination spools on failure
                    $stream = $this->readStream($source);
                    $this->writeStream($destination, $stream, $config);

                    if (is_resource($stream)) {
                        fclose($stream);
                    }

                    $span->outcome(ObjectStorageOutcome::CopiedByRewriting);
                } catch (\Throwable) {
                    throw $exception;
                }
            }
        }, static fn (\Throwable $exception): FilesystemException => UnableToCopyFile::fromLocationTo($source, $destination, $exception));
    }

    /**
     * @template T
     * @param \Closure(ObjectStorageSpan): T $work
     * @param \Closure(\Throwable): FilesystemException $translate
     * @return T
     */
    private function operation(ObjectStorageOperation $operation, string $path, \Closure $work, \Closure $translate): mixed
    {
        return $this->patience->measure(fn (\Closure $storageFailed): mixed => $this->tracing->trace(
            $operation,
            $path,
            static function (ObjectStorageSpan $span) use ($work, $translate, $storageFailed): mixed {
                try {
                    return $work($span);
                } catch (\Throwable $exception) {
                    $span->storageFailed($exception);

                    throw ObjectStorageFailure::isUntranslated($exception) ? $translate($exception) : $exception;
                } finally {
                    // Also when the spool helped out: the time is gone
                    if ($span->hadOutage()) {
                        $storageFailed();
                    }
                }
            },
        ));
    }

    /**
     * @param string|resource $contents
     */
    private function spoolFailedWrite(string $path, mixed $contents, \Throwable $exception): void
    {
        try {
            $this->spool->spoolWrite($path, $contents, $this->describeError($exception));
        } catch (\Throwable $spoolException) {
            $this->logger->error('Object storage write failed and spooling failed too - upload is lost', [
                'exception' => $exception,
                'spool_exception' => $spoolException,
                'path' => $path,
            ]);

            throw $exception;
        }

        $this->collector->recordFailure($path);

        // Warning, not error: nothing is lost, the drain uploads it within minutes
        // and alerts at error level itself once the backlog stops draining
        // (UploadSpoolProcessor). A lost upload is the error above.
        $this->logger->warning('Object storage write failed - file spooled for automatic retry', [
            'exception' => $exception,
            'path' => $path,
        ]);
    }

    /**
     * @param resource $stream
     * @return resource
     */
    private function ensureSeekable($stream)
    {
        $metadata = stream_get_meta_data($stream);

        if ($metadata['seekable']) {
            return $stream;
        }

        $buffer = fopen('php://temp', 'r+b');
        assert(is_resource($buffer));
        stream_copy_to_stream($stream, $buffer);
        rewind($buffer);

        return $buffer;
    }

    private function describeError(\Throwable $exception): string
    {
        return $exception::class . ': ' . $exception->getMessage();
    }

    /**
     * Flysystem's S3 copy (and move = copy + delete) first reads the source's ACL (GetObjectAcl) to give the copy the
     * same one - unless told not to. The bucket is private and the app sets no per-object ACL (oneup_flysystem.php),
     * so the copy is private either way: skipping the read saves a request per copy on Hetzner, and the local Garage
     * does not implement GetObjectAcl at all (501).
     */
    private static function withoutRetainedVisibility(Config $config): Config
    {
        return $config->extend([Config::OPTION_RETAIN_VISIBILITY => false]);
    }
}
