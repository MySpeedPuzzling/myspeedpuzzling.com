<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DataImport;

use SpeedPuzzling\Web\Value\DataImport\ImportRowPhoto;
use SpeedPuzzling\Web\Value\DataImport\PuzzleTrackerPhoto;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Fetches one photo a player uploaded to Puzzle Tracker into a local file (docs/features/data-import/photos.md), with the
 * care GoogleSheetFile takes: one known host over https, no redirect followed, the host's address checked to be a public
 * one and pinned, the bytes counted while they arrive, bounded in time.
 *
 * **It answers, it never throws**: an exception of the HTTP client quotes the address, and the address is the key to the
 * photo. For the same reason the client is one of its own (no request log, no HTTP span).
 */
readonly final class ImportPhotoFile
{
    public const int MAX_BYTES = 15 * 1024 * 1024;
    private const float CONNECT_SECONDS = 4.0;
    private const float IDLE_SECONDS = 6.0;
    private const float TOTAL_SECONDS = 20.0;

    public function __construct(
        #[Autowire(service: 'data_import.photo_http_client')]
        private HttpClientInterface $client,
        private HostAddresses $hostAddresses,
    ) {
    }

    /**
     * @return null|ImportRowPhoto null = the file is at $localPath; else why it is not
     */
    public function fetchTo(#[\SensitiveParameter] PuzzleTrackerPhoto $photo, string $localPath): null|ImportRowPhoto
    {
        $addresses = $this->hostAddresses->of(PuzzleTrackerPhoto::HOST);

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false || IpUtils::isPrivateIp($address)) {
                return ImportRowPhoto::Failed;
            }
        }

        if ($addresses === []) {
            return ImportRowPhoto::Failed;
        }

        $response = null;

        try {
            $response = $this->client->request('GET', $photo->url, [
                'max_redirects' => 0,
                'resolve' => [PuzzleTrackerPhoto::HOST => $addresses[0]],
                'max_connect_duration' => self::CONNECT_SECONDS,
                'timeout' => self::IDLE_SECONDS,
                'max_duration' => self::TOTAL_SECONDS,
                'buffer' => false,
                'headers' => [
                    'User-Agent' => 'MySpeedPuzzling data import (+https://myspeedpuzzling.com)',
                    'Accept' => 'image/*',
                ],
            ]);
            $status = $response->getStatusCode();

            if ($status !== 200) {
                // Deleted or no longer shared stays so; anything else (over a quota, busy, down) may pass
                return in_array($status, [403, 404, 410], true) ? ImportRowPhoto::Gone : ImportRowPhoto::Failed;
            }

            return $this->receive($response, $localPath);
        } catch (ExceptionInterface) {
            return ImportRowPhoto::Failed;
        } finally {
            try {
                $response?->cancel();
            } catch (ExceptionInterface) {
                // Closing never hides the answer
            }
        }
    }

    /**
     * @throws ExceptionInterface
     */
    private function receive(ResponseInterface $response, string $localPath): null|ImportRowPhoto
    {
        $target = fopen($localPath, 'wb');

        if ($target === false) {
            return ImportRowPhoto::Failed;
        }

        $bytes = 0;

        try {
            foreach ($this->client->stream($response, self::IDLE_SECONDS) as $chunk) {
                if ($chunk->isTimeout()) {
                    return ImportRowPhoto::Failed;
                }

                $content = $chunk->getContent();
                $bytes += strlen($content);

                if ($bytes > self::MAX_BYTES) {
                    return ImportRowPhoto::Gone;
                }

                if ($content !== '' && fwrite($target, $content) !== strlen($content)) {
                    return ImportRowPhoto::Failed;
                }
            }
        } finally {
            fclose($target);
        }

        return $bytes === 0 ? ImportRowPhoto::Gone : null;
    }
}
