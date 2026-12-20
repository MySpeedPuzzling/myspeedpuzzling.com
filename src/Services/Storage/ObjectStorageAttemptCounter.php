<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Storage;

use Sentry\SentryBundle\Sentry;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Counts the requests one operation took (`storage.attempts` on its span, ObjectStorageTracing): it sits below the retrying
 * client (ObjectStorageHttpClientFactory), so 2 means that the first attempt failed and was retried. A copy or a listing
 * may take several requests by itself. Not the Sentry bundle's traceable client: its spans carry the full URL - the
 * object's key - and it would add tracing headers to signed requests.
 */
final class ObjectStorageAttemptCounter implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    private null|Sentry $sentry = null;

    public static function around(HttpClientInterface $client, Sentry $sentry): self
    {
        $counter = new self($client);
        $counter->sentry = $sentry;

        return $counter;
    }

    /**
     * @param array<mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        try {
            $span = $this->sentry?->getSpan();

            if ($span !== null && $span->getOp() === ObjectStorageTracing::OP) {
                $attempts = $span->getData('storage.attempts', 0);
                $span->setData(['storage.attempts' => (is_int($attempts) ? $attempts : 0) + 1]);
            }
        } catch (\Throwable) {
            // A trace is never worth a failed operation
        }

        return $this->client->request($method, $url, $options);
    }
}
