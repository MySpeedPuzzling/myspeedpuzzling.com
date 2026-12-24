<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The video of the organiser's YouTube stream (venue-parts.md §3 "As built: B", design §6.4) - the 11 characters YouTube
 * gives every video, read from the link the organiser pastes. "Watch the broadcast" builds every address of its own from
 * this id alone (the thumbnail, the embed), never from the pasted text. Never a stream key: a link without a video id (a
 * channel's page, `…/@name/live`, a studio address) is no link here.
 *
 * Read: `youtube.com/watch?v=ID` (also `m.`, `www.`, `music.`), `youtu.be/ID`, `youtube.com/live/ID`, `/embed/ID`,
 * `/shorts/ID`, `youtube-nocookie.com/embed/ID`; http or https, the scheme may be left out.
 */
final readonly class YoutubeVideoId
{
    private const string ID = '/^[A-Za-z0-9_-]{11}$/';
    private const array PATH_PREFIXES = ['live', 'embed', 'shorts', 'v'];

    private function __construct(
        public string $id,
    ) {
    }

    public static function fromLink(null|string $link): null|self
    {
        $link = trim((string) $link);

        if ($link === '' || strlen($link) > 300) {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $link) !== 1) {
            $link = 'https://' . $link;
        }

        $parts = parse_url($link);

        if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        $segments = array_values(array_filter(explode('/', $parts['path'] ?? ''), static fn (string $one): bool => $one !== ''));
        $candidate = null;

        if ($host === 'youtu.be') {
            $candidate = $segments[0] ?? null;
        } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'], true)) {
            if (($segments[0] ?? null) === 'watch') {
                parse_str($parts['query'] ?? '', $query);
                $candidate = is_string($query['v'] ?? null) ? $query['v'] : null;
            } elseif (count($segments) >= 2 && in_array($segments[0], self::PATH_PREFIXES, true)) {
                $candidate = $segments[1];
            }
        }

        return is_string($candidate) && preg_match(self::ID, $candidate) === 1 ? new self($candidate) : null;
    }

    /**
     * What is stored (OnlineStageSettings::$youtubeUrl) and shown to the organiser: one plain watch link
     */
    public function watchUrl(): string
    {
        return 'https://www.youtube.com/watch?v=' . $this->id;
    }

    /**
     * The picture of the facade - YouTube's own still of the video, before anything of YouTube runs
     */
    public function thumbnailUrl(): string
    {
        return 'https://i.ytimg.com/vi/' . $this->id . '/hqdefault.jpg';
    }

    /**
     * The player after a tap - the privacy-enhanced host, playing at once and inline on phones
     */
    public function embedUrl(): string
    {
        return 'https://www.youtube-nocookie.com/embed/' . $this->id . '?autoplay=1&playsinline=1&rel=0';
    }
}
