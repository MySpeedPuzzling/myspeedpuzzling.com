<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Storage;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Gives every request to the storage what is left of the web request's patience (ObjectStoragePatience). Sits on top of
 * the retrying client: its retry is part of what is limited.
 */
final class PatientObjectStorageHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    private null|ObjectStoragePatience $patience = null;

    public static function around(HttpClientInterface $client, ObjectStoragePatience $patience): self
    {
        $patient = new self($client);
        $patient->patience = $patience;

        return $patient;
    }

    /**
     * @param array<mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->client->request($method, $url, ($this->patience?->limits() ?? []) + $options);
    }
}
