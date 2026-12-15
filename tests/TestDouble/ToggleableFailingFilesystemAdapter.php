<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Stands in for the raw S3 adapter (app.storage.s3_adapter) in tests. Default
 * is a plain in-memory pass-through; setFailing(true) simulates an object
 * storage outage, with the HTTP client's exception as the cause. fileExists() then throws a raw \RuntimeException on purpose:
 * the real AsyncAwsS3Adapter leaks unwrapped AsyncAws NetworkException there.
 */
final class ToggleableFailingFilesystemAdapter implements FilesystemAdapter
{
    private ClockedInMemoryFilesystemAdapter $inner;

    private bool $failing = false;

    /** @var list<string> */
    private array $stuck = [];

    public function __construct(ClockInterface $clock)
    {
        $this->inner = new ClockedInMemoryFilesystemAdapter($clock);
    }

    public function setFailing(bool $failing): void
    {
        $this->failing = $failing;
    }

    /**
     * Failures stick to single objects: only those whose path contains one of these fail
     */
    public function setStuck(string ...$pathParts): void
    {
        $this->stuck = array_values($pathParts);
    }

    public function fileExists(string $path): bool
    {
        if ($this->fails($path)) {
            throw new \RuntimeException('Simulated object storage network timeout');
        }

        return $this->inner->fileExists($path);
    }

    public function directoryExists(string $path): bool
    {
        return $this->inner->directoryExists($path);
    }

    public function write(string $path, string $contents, Config $config): void
    {
        if ($this->fails($path)) {
            throw UnableToWriteFile::atLocation($path, 'Simulated object storage outage', self::outage());
        }

        $this->inner->write($path, $contents, $config);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        if ($this->fails($path)) {
            // The real S3 attempt consumes (part of) the stream before failing
            fread($contents, 3);

            throw UnableToWriteFile::atLocation($path, 'Simulated object storage outage', self::outage());
        }

        $this->inner->writeStream($path, $contents, $config);
    }

    public function read(string $path): string
    {
        if ($this->fails($path)) {
            throw UnableToReadFile::fromLocation($path, 'Simulated object storage outage', self::outage());
        }

        return $this->inner->read($path);
    }

    public function readStream(string $path)
    {
        if ($this->fails($path)) {
            throw UnableToReadFile::fromLocation($path, 'Simulated object storage outage', self::outage());
        }

        return $this->inner->readStream($path);
    }

    public function delete(string $path): void
    {
        if ($this->fails($path)) {
            throw UnableToDeleteFile::atLocation($path, 'Simulated object storage outage', self::outage());
        }

        $this->inner->delete($path);
    }

    public function deleteDirectory(string $path): void
    {
        $this->inner->deleteDirectory($path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->inner->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->inner->setVisibility($path, $visibility);
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->inner->visibility($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        if ($this->fails($path)) {
            throw UnableToRetrieveMetadata::mimeType($path, 'Simulated object storage outage', self::outage());
        }

        return $this->inner->mimeType($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        if ($this->fails($path)) {
            throw UnableToRetrieveMetadata::lastModified($path, 'Simulated object storage outage', self::outage());
        }

        return $this->inner->lastModified($path);
    }

    public function fileSize(string $path): FileAttributes
    {
        if ($this->fails($path)) {
            throw UnableToRetrieveMetadata::fileSize($path, 'Simulated object storage outage', self::outage());
        }

        return $this->inner->fileSize($path);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        return $this->inner->listContents($path, $deep);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->inner->move($source, $destination, $config);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        if ($this->fails($source) || $this->fails($destination)) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, self::outage());
        }

        $this->inner->copy($source, $destination, $config);
    }

    private function fails(string $path): bool
    {
        return $this->failing || array_any($this->stuck, static fn (string $part): bool => str_contains($path, $part));
    }

    private static function outage(): TransportException
    {
        return new TransportException('Simulated idle timeout');
    }
}
