<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\Card\CardVersion;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use SpeedPuzzling\Web\Value\PuzzledCardVariant;

/**
 * The `{version}` segment of a player's own "Puzzled" card URL (puzzled_card): `<owner id, 32 hex>-<card version,
 * 16 hex>-<signature, 32 hex>`. The apps' `share` bridge downloads the image WITHOUT the WebView's cookies (iOS
 * URLSession.shared, Android HttpURLConnection), so the URL itself must say whose card it is and prove the server
 * issued it: the signature is an HMAC-SHA256 with the kernel secret over
 * `puzzled-card|<owner id>|<year>|<variant>|<style>|<locale>|<RecapFacts::VERSION>|<card version>`, cut to 128 bits.
 * A URL with any part changed, of another year, variant, style or language, or of an older facts version is no card
 * (404).
 * Only the server hands one out, to the card's owner (PuzzledCardUrls).
 */
readonly final class PuzzledCardSignature
{
    private const int SIGNATURE_LENGTH = 32;
    public const string PATTERN = '[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{32}';

    public function __construct(
        private string $kernelSecret,
    ) {
    }

    public function token(string $playerId, int $year, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale, string $cardVersion): string
    {
        $owner = str_replace('-', '', strtolower($playerId));

        return $owner . '-' . $cardVersion . '-' . $this->signature($owner, $year, $variant, $style, $locale, $cardVersion);
    }

    /**
     * The owner's player id and the card version of a token this server signed - null for anything else
     *
     * @return null|array{playerId: string, cardVersion: string}
     */
    public function verify(string $token, int $year, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale): null|array
    {
        if (preg_match('/^' . self::PATTERN . '$/D', $token) !== 1) {
            return null;
        }

        [$owner, $cardVersion, $signature] = explode('-', $token);

        if (CardVersion::looksValid($cardVersion) === false) {
            return null;
        }

        if (hash_equals($this->signature($owner, $year, $variant, $style, $locale, $cardVersion), $signature) === false) {
            return null;
        }

        $playerId = sprintf('%s-%s-%s-%s-%s', substr($owner, 0, 8), substr($owner, 8, 4), substr($owner, 12, 4), substr($owner, 16, 4), substr($owner, 20));

        if (Uuid::isValid($playerId) === false) {
            return null;
        }

        return ['playerId' => $playerId, 'cardVersion' => $cardVersion];
    }

    private function signature(string $owner, int $year, PuzzledCardVariant $variant, PuzzledCardStyle $style, string $locale, string $cardVersion): string
    {
        $signed = implode('|', ['puzzled-card', $owner, $year, $variant->value, $style->value, $locale, RecapFacts::VERSION, $cardVersion]);

        return substr(hash_hmac('sha256', $signed, $this->kernelSecret), 0, self::SIGNATURE_LENGTH);
    }
}
