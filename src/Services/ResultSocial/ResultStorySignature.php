<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

/**
 * The `{signature}` of a result's story card URL (result_social_story_card, docs/features/home-feed/
 * phase-3-reactions-share.md D-card-url): an HMAC-SHA256 with the kernel secret over `result-story|<time id>|<locale>`,
 * cut to 128 bits (the PuzzledCardSignature pattern). The apps' `share` bridge downloads the image WITHOUT the WebView's
 * cookies, so the URL itself proves the server issued it - to the tracker only (ResultStoryUrls). No version in it: it
 * is printed without computing facts, and a rank that moves between opening and sharing never breaks the share.
 * Privacy, verification and secrecy are checked live on every request anyway.
 */
readonly final class ResultStorySignature
{
    private const int LENGTH = 32;
    public const string PATTERN = '[0-9a-f]{32}';

    public function __construct(
        private string $kernelSecret,
    ) {
    }

    public function sign(string $timeId, string $locale): string
    {
        return substr(hash_hmac('sha256', implode('|', ['result-story', strtolower($timeId), $locale]), $this->kernelSecret), 0, self::LENGTH);
    }

    public function isValid(string $signature, string $timeId, string $locale): bool
    {
        return preg_match('/^' . self::PATTERN . '$/D', $signature) === 1 && hash_equals($this->sign($timeId, $locale), $signature);
    }
}
