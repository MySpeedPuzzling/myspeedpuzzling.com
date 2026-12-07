<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Icecat;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\IcecatFailure;
use SpeedPuzzling\Web\Results\IcecatProduct;
use SpeedPuzzling\Web\Value\Ean;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Asks Open Icecat (the free part of the Icecat product catalogue) what a barcode the catalogue does not know is -
 * the fallback of a missed scan (docs/features/barcode-scanner/missed-scan-suggestions.md, "Open Icecat").
 *
 * - One GET with a hard 2.5 s limit; a timeout, an error or an answer it cannot read is "nothing known" (null) and an
 *   info line in the barcode_scanner channel - never an exception, never a Sentry issue: Icecat being slow or down is
 *   routine and the scan simply shows today's "not found".
 * - Answers are cached: a product for 30 days, "not in Open Icecat" for 7 days, a failure never (the next scan asks
 *   again). Icecat says "not known" with HTTP 400 StatusCode 16 ("The GTIN can not be found"), or 404 / 403 (only in
 *   the paid Full Icecat).
 * - Icecat refusing **our account** (StatusCode 3 "the Icecat user is unknown", 18 "Not found user by API Token" - both
 *   HTTP 404) is a failure, never cached as "not known", and a warning: someone has to fix `ICECAT_USERNAME` /
 *   `ICECAT_API_TOKEN` (a rotated token), otherwise every lookup stays empty.
 * - `ICECAT_USERNAME` empty switches it off. `ICECAT_API_TOKEN` (optional, a secret) goes as the `api-token` header:
 *   Icecat recommends it on every request, and a request with it skips the account's IP check. Production uses our own
 *   account + token; `.env` keeps the public `openIcecat-live` (needs no token).
 * - The data is shown to the player, never stored (licence: credit line, no ML training).
 */
final readonly class IcecatLookup
{
    private const string URL = 'https://live.icecat.biz/api';
    private const float TIMEOUT_SECONDS = 2.5;
    private const int FOUND_SECONDS = 30 * 86400;
    private const int NOT_FOUND_SECONDS = 7 * 86400;
    private const int MAX_PIECES = 60000;
    private const int GTIN_NOT_FOUND = 16;
    /** Icecat's StatusCode when it refuses the account: 3 = unknown user name, 18 = unknown API token */
    private const array ACCOUNT_REFUSED = [3, 18];

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheItemPoolInterface $icecatLookupCache,
        #[Autowire(env: 'ICECAT_USERNAME')]
        private string $username,
        #[Autowire(env: 'ICECAT_API_TOKEN')]
        private string $apiToken,
        #[Autowire(service: 'monolog.logger.barcode_scanner')]
        private LoggerInterface $logger,
    ) {
    }

    public function isEnabled(): bool
    {
        return trim($this->username) !== '';
    }

    public function byEan(string $code): null|IcecatProduct
    {
        $ean = Ean::tryFrom($code);

        if ($ean === null || $this->isEnabled() === false) {
            return null;
        }

        // Icecat keys products by the 13-digit GTIN - a UPC-A with its leading zero
        $gtin = str_pad($ean->normalized(), 13, '0', STR_PAD_LEFT);

        $item = $this->icecatLookupCache->getItem('icecat_' . $gtin);

        if ($item->isHit()) {
            $cached = $item->get();

            return is_array($cached) ? IcecatProduct::fromArray($cached) : null;
        }

        $answer = $this->fetch($gtin);

        // A failure is never cached: the next scan asks again
        if ($answer instanceof IcecatFailure) {
            $context = [
                'gtin' => $gtin,
                'reason' => $answer->reason,
            ];

            if ($answer->accountRefused) {
                $this->logger->warning('Open Icecat refused our account - check ICECAT_USERNAME / ICECAT_API_TOKEN', $context);
            } else {
                $this->logger->info('Open Icecat lookup failed', $context);
            }

            return null;
        }

        $item->set($answer?->toArray() ?? []);
        $item->expiresAfter($answer === null ? self::NOT_FOUND_SECONDS : self::FOUND_SECONDS);
        $this->icecatLookupCache->save($item);

        return $answer;
    }

    /**
     * The product, null when Open Icecat does not know it, or why the request failed (a failure must not be cached)
     */
    private function fetch(string $gtin): null|IcecatFailure|IcecatProduct
    {
        try {
            $response = $this->httpClient->request('GET', self::URL, [
                'query' => [
                    'UserName' => $this->username,
                    'Language' => 'en',
                    'GTIN' => $gtin,
                ],
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'headers' => $this->headers(),
            ]);

            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            return new IcecatFailure($e->getMessage());
        }

        if ($status === 200) {
            return self::product($data);
        }

        $icecatStatus = $data['StatusCode'] ?? null;
        $message = is_string($data['Message'] ?? null) ? $data['Message'] : '';

        if (in_array($icecatStatus, self::ACCOUNT_REFUSED, true)) {
            return new IcecatFailure('HTTP ' . $status . ': ' . $message, accountRefused: true);
        }

        // 400 + StatusCode 16 = unknown code, 404 = unknown, 403 = only in the paid Full Icecat: "Open Icecat does not know it"
        if (($status === 400 && $icecatStatus === self::GTIN_NOT_FOUND) || $status === 404 || $status === 403) {
            return null;
        }

        return new IcecatFailure('HTTP ' . $status . ($message !== '' ? ': ' . $message : ''));
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $headers = ['Accept' => 'application/json'];
        $token = trim($this->apiToken);

        if ($token !== '') {
            $headers['api-token'] = $token;
        }

        return $headers;
    }

    /**
     * @param array<mixed> $data
     */
    public static function product(array $data): null|IcecatProduct
    {
        $product = $data['data'] ?? null;

        if (is_array($product) === false || is_array($product['GeneralInfo'] ?? null) === false) {
            return null;
        }

        $info = $product['GeneralInfo'];
        $brand = is_string($info['Brand'] ?? null) ? trim($info['Brand']) : '';

        if ($brand === '') {
            return null;
        }

        $brandCode = is_string($info['BrandPartCode'] ?? null) ? trim($info['BrandPartCode']) : '';
        // Some products list their barcode as the brand's code - no brand code then
        $brandCode = $brandCode === '' || preg_match('/^\d{12,14}$/', $brandCode) === 1 ? null : $brandCode;
        $title = is_string($info['Title'] ?? null) ? $info['Title'] : '';
        $pieces = null;
        $isPuzzle = stripos($title, 'puzzle') !== false;

        foreach (is_array($product['FeaturesGroups'] ?? null) ? $product['FeaturesGroups'] : [] as $group) {
            $features = is_array($group) && is_array($group['Features'] ?? null) ? $group['Features'] : [];

            foreach ($features as $feature) {
                if (is_array($feature) === false) {
                    continue;
                }

                $featureName = self::featureName($feature);
                $value = $feature['PresentationValue'] ?? null;

                if (is_string($featureName) === false || is_string($value) === false) {
                    continue;
                }

                if ($pieces === null && stripos($featureName, 'piece') !== false) {
                    $pieces = self::piecesFrom($value);
                }

                if (stripos($featureName, 'product type') !== false && stripos($value, 'puzzle') !== false) {
                    $isPuzzle = true;
                }
            }
        }

        // A barcode of something else (a board game of the same brand) is no puzzle suggestion
        if ($isPuzzle === false) {
            return null;
        }

        $name = is_string($info['ProductName'] ?? null) ? $info['ProductName'] : '';

        return new IcecatProduct(
            brand: $brand,
            name: self::cleanName($name, $brand, $brandCode),
            piecesCount: $pieces,
            brandCode: $brandCode,
        );
    }

    /**
     * The product name as a puzzle name: without the brand, the article number, the piece count and the word "puzzle"
     * ("58608 Zac Kinkade Kingdom of Heaven Puzzle, 1,000 Pieces" → "Zac Kinkade Kingdom of Heaven"). Null when only a
     * number is left (Clementoni lists "39774").
     */
    public static function cleanName(string $name, string $brand, null|string $brandCode): null|string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if ($brand !== '' && stripos($name, $brand . ' ') === 0) {
            $name = trim(substr($name, strlen($brand)));
        }

        if ($brandCode !== null && $brandCode !== '' && stripos($name, $brandCode) === 0) {
            $name = trim(substr($name, strlen($brandCode)));
        }

        $pieceWords = '(?:pieces?|pcs\.?|pc\(s\)|teile?|pezzi|pièces|piezas|dílků|elementów)';
        $count = '(?:\d+\s*[×x]\s*)?\d{1,3}(?:[.,\s]?\d{3})*\s*(?:xl\s*)?';

        // A leading "Puzzle 1000 pezzi …"
        $name = preg_replace("/^(?:(?:jigsaw\\s+)?puzzle\\s+)?(?:{$count}{$pieceWords}(?!\\w)\\s*)?/iu", '', $name) ?? $name;
        // "…, 1,000 Pieces", "… (500 pieces)", "… 1000pcs", "… 3×24 Pieces", "… 1000 pc(s) Animals" and everything after it
        $name = preg_replace("/[\\s,(\\-]*{$count}{$pieceWords}(?!\\w).*$/iu", '', $name) ?? $name;
        // An article number left in it ("39349.7")
        $name = preg_replace('/\b\d{5,}(?:\.\d)?\b/u', '', $name) ?? $name;
        $name = preg_replace('/\s*(?:jigsaw\s+)?puzzle\s*$/iu', '', $name) ?? $name;
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        $name = preg_replace('/^[\s\-–,:;(]+|[\s\-–,:;(]+$/u', '', $name) ?? $name;

        // Only a number left, or a piece of the brand's own name (Icecat lists "ementoni 39349.7 - 1000 Teil …")
        if ($name === '' || preg_match('/^[\d\s.\-]+$/', $name) === 1 || str_ends_with(mb_strtolower($brand), mb_strtolower($name))) {
            return null;
        }

        return mb_substr($name, 0, 200);
    }

    /**
     * @param array<mixed> $feature
     */
    private static function featureName(array $feature): null|string
    {
        $definition = $feature['Feature'] ?? null;
        $name = is_array($definition) ? ($definition['Name'] ?? null) : null;
        $value = is_array($name) ? ($name['Value'] ?? null) : null;

        return is_string($value) ? $value : null;
    }

    private static function piecesFrom(string $value): null|int
    {
        if (preg_match('/\d[\d.,\s]*/', $value, $match) !== 1) {
            return null;
        }

        $pieces = (int) preg_replace('/\D/', '', $match[0]);

        return $pieces >= 2 && $pieces <= self::MAX_PIECES ? $pieces : null;
    }
}
