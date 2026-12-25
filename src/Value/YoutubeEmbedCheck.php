<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What YouTube's oEmbed answered about the Broadcast's stream when the director saved its link (YoutubeOembed,
 * venue-parts.md §3 "As built: B"). Measured 2026-12-25 against `https://www.youtube.com/oembed?url=…&format=json`:
 * - 200 = a public or unlisted video that plays in other sites (a scheduled live stream that has not started answers 200
 *   too) - Embeddable;
 * - 401 "Unauthorized" = its owner turned off "Allow embedding" - EmbeddingOff: kept, the watch page links out;
 * - 403 "Forbidden" = a private video - Private: kept with a warning (a stream may stay private until the show);
 * - 400 "Bad Request" / 404 "Not Found" = YouTube does not know the video (unknown ids answer either) - NotFound: kept
 *   with a warning, never refused (a stream created seconds ago, a brief or regional answer must not block a director);
 * - anything else (no answer within the timeout, 429, 5xx) = Unchecked: kept, no verdict, never blocks the organiser.
 */
enum YoutubeEmbedCheck: string
{
    case Embeddable = 'embeddable';
    case EmbeddingOff = 'embedding_off';
    case Private = 'private';
    case NotFound = 'not_found';
    case Unchecked = 'unchecked';

    public static function ofStatus(int $status): self
    {
        return match ($status) {
            200 => self::Embeddable,
            401 => self::EmbeddingOff,
            403 => self::Private,
            400, 404 => self::NotFound,
            default => self::Unchecked,
        };
    }

    /**
     * What is stored with the link (OnlineStageSettings::$youtubeEmbeddable): true / false only when YouTube said so,
     * null = no verdict (private, unchecked)
     */
    public function embeddable(): null|bool
    {
        return match ($this) {
            self::Embeddable => true,
            self::EmbeddingOff => false,
            default => null,
        };
    }
}
