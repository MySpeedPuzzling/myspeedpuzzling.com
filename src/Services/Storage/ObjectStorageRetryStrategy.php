<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Storage;

use AsyncAws\Core\HttpClient\AwsRetryStrategy;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * AsyncAws' rules, and a read is judged only when its whole body is here. Otherwise the retrying client lets go of a
 * response as soon as good headers arrive, and a body that stops halfway is never retried (Sentry WEB-JK, 2026-12-15).
 *
 * "Undecided" (null) makes RetryableHttpClient hold the body back until its end; a failed attempt's bytes are thrown away
 * with it, so the caller gets one attempt's body or none. The bytes wait in memory for that: our largest objects are
 * photos of 60 MB (PhotoUploadLimits).
 */
final class ObjectStorageRetryStrategy extends AwsRetryStrategy
{
    public function shouldRetry(AsyncContext $context, null|string $responseContent, null|TransportExceptionInterface $exception): null|bool
    {
        if (
            $exception === null
            && $responseContent === null
            && $context->getInfo('http_method') === 'GET'
            && intdiv($context->getStatusCode(), 100) === 2
        ) {
            return null;
        }

        return parent::shouldRetry($context, $responseContent, $exception);
    }
}
