<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Apple;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\InvalidAppStoreSignedData;
use SpeedPuzzling\Web\Value\StoreEnvironment;

/**
 * A verified, decoded JWSTransaction (App Store Server API "JWSTransactionDecodedPayload").
 */
final readonly class AppStoreTransaction
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $transactionId,
        public string $originalTransactionId,
        public string $productId,
        public StoreEnvironment $environment,
        public null|string $appAccountToken,
        public null|DateTimeImmutable $expiresAt,
        public null|DateTimeImmutable $originalPurchaseDate,
        public null|DateTimeImmutable $revokedAt,
        public null|string $revocationReason,
        public string $ownershipType,
        public bool $isFreeTrialOffer,
        public array $payload,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @throws InvalidAppStoreSignedData
     */
    public static function fromPayload(array $payload, StoreEnvironment $environment): self
    {
        $transactionId = self::idString($payload['transactionId'] ?? null);
        $originalTransactionId = self::idString($payload['originalTransactionId'] ?? null);
        $productId = $payload['productId'] ?? null;

        if ($transactionId === null || $originalTransactionId === null || !is_string($productId) || $productId === '') {
            throw new InvalidAppStoreSignedData('The transaction lacks its ids.');
        }

        $token = $payload['appAccountToken'] ?? null;
        $revocationReason = $payload['revocationReason'] ?? null;

        return new self(
            transactionId: $transactionId,
            originalTransactionId: $originalTransactionId,
            productId: $productId,
            environment: $environment,
            appAccountToken: is_string($token) && $token !== '' ? strtolower($token) : null,
            expiresAt: AppStoreSignedDataVerifier::milliseconds($payload['expiresDate'] ?? null),
            originalPurchaseDate: AppStoreSignedDataVerifier::milliseconds($payload['originalPurchaseDate'] ?? null),
            revokedAt: AppStoreSignedDataVerifier::milliseconds($payload['revocationDate'] ?? null),
            revocationReason: is_scalar($revocationReason) ? (string) $revocationReason : null,
            ownershipType: is_string($payload['inAppOwnershipType'] ?? null) ? $payload['inAppOwnershipType'] : 'PURCHASED',
            // offerType 1 = introductory offer; offerDiscountType FREE_TRIAL (H §13.3)
            isFreeTrialOffer: ($payload['offerType'] ?? null) === 1 && ($payload['offerDiscountType'] ?? null) === 'FREE_TRIAL',
            payload: $payload,
        );
    }

    private static function idString(mixed $value): null|string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' && strlen($value) <= 64 ? $value : null;
    }
}
