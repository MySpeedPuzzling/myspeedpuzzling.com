<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Storage;

use AsyncAws\Core\Exception\Exception as AsyncAwsException;
use AsyncAws\Core\Exception\Http\ServerException;
use League\Flysystem\FilesystemException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Tells the storage's failures from everything else that can be thrown on the way (FailoverS3Adapter).
 */
final class ObjectStorageFailure
{
    /**
     * A failure of the storage that is no FilesystemException: AsyncAwsS3Adapter wraps what happens until the headers
     * arrive, not a body that stops halfway nor a timeout of fileExists(). A bug (\Error, \LogicException) is never one.
     */
    public static function isUntranslated(\Throwable $exception): bool
    {
        if ($exception instanceof FilesystemException || $exception instanceof \LogicException) {
            return false;
        }

        return $exception instanceof HttpClientException || $exception instanceof AsyncAwsException;
    }

    /**
     * The storage did not answer or could not serve the request - the object may well be there. False = it answered, and
     * said no: above all "no such object".
     */
    public static function isOutage(\Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof TransportExceptionInterface || $cause instanceof ServerException) {
                return true;
            }
        }

        return false;
    }
}
