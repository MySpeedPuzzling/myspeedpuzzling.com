<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Tells a crawler or a link-preview fetcher from a person by the User-Agent. Sharing a link in a chat makes the app
 * (WhatsApp, Messenger, Slack, Discord…) fetch it for the preview card, with no cookies - each share would otherwise
 * look like a new visitor. A missing User-Agent is a script, not a browser.
 */
final class LinkPreviewBot
{
    private const string PATTERN = '~bot\b|bot/|crawl|spider|slurp|preview|facebookexternalhit|facebookcatalog|meta-externalagent'
        . '|whatsapp|telegram|skypeuripreview|embedly|vkshare|pinterest|bitlybot|outbrain|quora link|bingpreview'
        . '|headlesschrome|lighthouse|curl/|wget/|python-|python/|go-http-client|okhttp|java/|libwww|httpclient|axios|node-fetch'
        . '|monitor|uptime|scanner|validator~i';

    /**
     * Apps that fetch a shared link only to show its preview - never a search engine, which must follow the link itself
     * (docs/features/profile-link.md). iMessage names itself facebookexternalhit and Twitterbot.
     */
    private const string PREVIEW_ONLY = '~facebookexternalhit|facebot|twitterbot|^whatsapp/|telegrambot|discordbot|slackbot|slack-imgproxy'
        . '|linkedinbot|skypeuripreview|viber|redditbot|mastodon|bluesky cardyb|iframely|embedly|vkshare~i';

    public static function fetchesPreviewOnly(null|string $userAgent): bool
    {
        return $userAgent !== null && preg_match(self::PREVIEW_ONLY, $userAgent) === 1;
    }

    public static function matches(null|string $userAgent): bool
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return true;
        }

        return preg_match(self::PATTERN, $userAgent) === 1;
    }
}
