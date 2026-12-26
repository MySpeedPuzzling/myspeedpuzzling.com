<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Value\YoutubeEmbedCheck;
use SpeedPuzzling\Web\Value\YoutubeVideoId;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Asks YouTube's public oEmbed endpoint whether the Broadcast's stream can play on "Watch the broadcast"
 * (venue-parts.md §3 "As built: B"), when the director saves its link - before the message is dispatched, so no lock
 * and no transaction waits for YouTube. Only the plain watch link built from the video's id leaves us (never the pasted
 * text, never a cookie, a name or an id of ours); only the status is read (YoutubeEmbedCheck::ofStatus()).
 *
 * YouTube not answering within TIMEOUT_SECONDS, or answering with something we cannot read, is Unchecked, logged at
 * info: the link is saved without a verdict, the organiser is never blocked by YouTube's trouble.
 */
readonly final class YoutubeOembed
{
    private const string ENDPOINT = 'https://www.youtube.com/oembed';
    private const float TIMEOUT_SECONDS = 3.0;

    public function __construct(
        #[Autowire(service: 'youtube_oembed.http_client')]
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
    ) {
    }

    public function check(YoutubeVideoId $video): YoutubeEmbedCheck
    {
        try {
            $response = $this->httpClient->request('GET', self::ENDPOINT, [
                'query' => ['url' => $video->watchUrl(), 'format' => 'json'],
                'headers' => ['Accept' => 'application/json'],
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
            // Nothing of the answer is used but its status: the body is left unread
            $response->cancel();
        } catch (ExceptionInterface $exception) {
            $this->logger->info('YouTube oEmbed did not answer about a broadcast stream', [
                'exception' => $exception,
                'video' => $video->id,
            ]);

            return YoutubeEmbedCheck::Unchecked;
        }

        $check = YoutubeEmbedCheck::ofStatus($status);

        if ($check === YoutubeEmbedCheck::Unchecked) {
            $this->logger->info('YouTube oEmbed answered a broadcast stream with an unexpected status', [
                'status' => $status,
                'video' => $video->id,
            ]);
        }

        return $check;
    }
}
