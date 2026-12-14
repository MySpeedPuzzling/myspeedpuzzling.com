<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Apple;

use Firebase\JWT\JWT;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;

/**
 * The compact JWS StoreKit's `Product.PurchaseOption.introductoryOfferEligibility(compactJWS:)` takes (row A10): our
 * server decides whether the purchase gets the intro offer, so one trial rule holds on the web and in the apps (H §8,
 * §13.3). Format per Apple's "Generating JWS to sign App Store requests" (read 2026-12-02): header `alg` ES256, `kid`,
 * `typ` JWT; claims `iss`, `iat`, `aud` = "introductory-offer-eligibility", `bid`, a one-time `nonce`, `productId`,
 * `allowIntroductoryOffer`, `transactionId` - and **no `exp`** ("including it makes the request fail"; H's header
 * `typ` and 5-minute `exp` are not what Apple documents). Signed with the same In-App Purchase key as the API calls.
 */
readonly class AppleIntroOfferEligibilitySigner
{
    public function __construct(
        private ClockInterface $clock,
        private string $keyId,
        private string $issuerId,
        private string $privateKey,
        private string $bundleId,
    ) {
    }

    /**
     * The .p8 content as Infisical / env transport hands it over - real newlines may arrive as literal `\n` (as
     * APPLE_PRIVATE_KEY does, AppleProviderWithInlineKey)
     */
    public static function pem(#[\SensitiveParameter] string $privateKey): string
    {
        return str_replace('\\n', "\n", trim($privateKey));
    }

    /**
     * @throws StoreApiUnavailable the key is not configured or cannot sign
     */
    public function sign(string $productId, bool $allowIntroductoryOffer, string $transactionId): string
    {
        if ($this->keyId === '' || $this->issuerId === '' || $this->privateKey === '' || $this->bundleId === '') {
            throw new StoreApiUnavailable('The In-App Purchase key is not configured.');
        }

        try {
            return JWT::encode([
                'iss' => $this->issuerId,
                'iat' => $this->clock->now()->getTimestamp(),
                'aud' => 'introductory-offer-eligibility',
                'bid' => $this->bundleId,
                // Random on purpose: a one-time request id, never stored or compared (SqlCreatedIdsCoverageTest allows v7)
                'nonce' => Uuid::uuid7()->toString(),
                'productId' => $productId,
                'allowIntroductoryOffer' => $allowIntroductoryOffer,
                'transactionId' => $transactionId,
            ], self::pem($this->privateKey), 'ES256', $this->keyId, ['typ' => 'JWT']);
        } catch (\Throwable $exception) {
            throw new StoreApiUnavailable('The In-App Purchase key cannot sign.', previous: $exception);
        }
    }
}
