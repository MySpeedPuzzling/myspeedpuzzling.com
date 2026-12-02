<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Apple;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidAppStoreSignedData;
use SpeedPuzzling\Web\Value\StoreEnvironment;

/**
 * Verifies what Apple signs - App Store Server Notifications V2, transactions and renewal infos from the App Store
 * Server API, and the transaction a device posts (H §12.2). A port of Apple's own SignedDataVerifier
 * (app-store-server-library-python, `signed_data_verifier.py`) on PHP's openssl:
 *
 * 1. header `alg` = ES256, `x5c` = exactly 3 certificates (leaf, intermediate, root);
 * 2. the intermediate is signed by a pinned root (Apple Root CA - G3, config/store-billing/AppleRootCA-G3.cer) -
 *    `x5c[2]` is never trusted (Apple's library ignores it too, and its test vectors carry one that differs from their
 *    test CA);
 * 3. leaf signed by the intermediate (names chain too), the intermediate is a CA and
 *    carries OID 1.2.840.113635.100.6.2.1, the leaf 1.2.840.113635.100.6.11.1 and a P-256 key;
 * 4. every certificate valid at the payload's `signedDate` (as Apple's library does with online checks off; OCSP off
 *    in v1, H §12.2 step 4);
 * 5. the JWS signature with the leaf's key;
 * 6. payload: our bundle id, environment Production or Sandbox (Xcode / LocalTesting are signed by Xcode, never by
 *    Apple - rejected, row A32), and in Production our app's Apple ID (absent in sandbox notifications, row A15).
 *
 * Empty configuration rejects everything: no bundle id or app Apple ID = nothing matches. The roots are a constructor
 * argument only so the tests can pin a test PKI - production always loads the committed Apple root.
 */
final readonly class AppStoreSignedDataVerifier
{
    public const string ROOT_CERTIFICATE_PATH = __DIR__ . '/../../../../config/store-billing/AppleRootCA-G3.cer';
    public const string INTERMEDIATE_OID = '1.2.840.113635.100.6.2.1';
    public const string LEAF_OID = '1.2.840.113635.100.6.11.1';

    /** @var list<string> DER bytes */
    private array $trustedRoots;

    /**
     * @param null|list<string> $trustedRootsDer null = the committed Apple Root CA - G3
     */
    public function __construct(
        private string $bundleId,
        private string $appAppleId,
        private ClockInterface $clock,
        null|array $trustedRootsDer = null,
    ) {
        if ($trustedRootsDer === null) {
            $root = file_get_contents(self::ROOT_CERTIFICATE_PATH);
            $trustedRootsDer = $root === false ? [] : [$root];
        }

        $this->trustedRoots = $trustedRootsDer;
    }

    /**
     * A notification's `signedPayload`. Its nested signed transaction and renewal info are verified as well.
     *
     * @throws InvalidAppStoreSignedData
     */
    public function verifyNotification(string $signedPayload): AppStoreNotification
    {
        $payload = $this->decode($signedPayload);

        $data = self::arrayOrNull($payload['data'] ?? null)
            ?? self::arrayOrNull($payload['summary'] ?? null)
            ?? self::arrayOrNull($payload['appData'] ?? null)
            ?? self::arrayOrNull($payload['externalPurchaseToken'] ?? null);

        if ($data === null) {
            throw new InvalidAppStoreSignedData('The notification carries no app data.');
        }

        $environment = $this->assertOurApp($data['bundleId'] ?? null, $data['appAppleId'] ?? null, $data['environment'] ?? null);

        $type = $payload['notificationType'] ?? null;
        $notificationId = $payload['notificationUUID'] ?? null;

        if (!is_string($type) || $type === '' || !is_string($notificationId) || $notificationId === '') {
            throw new InvalidAppStoreSignedData('The notification has no type or id.');
        }

        $transaction = null;

        if (is_string($data['signedTransactionInfo'] ?? null)) {
            $transaction = $this->verifyTransaction($data['signedTransactionInfo']);
        }

        return new AppStoreNotification(
            notificationId: $notificationId,
            type: $type,
            subtype: is_string($payload['subtype'] ?? null) ? $payload['subtype'] : null,
            environment: $environment,
            signedAt: self::milliseconds($payload['signedDate'] ?? null),
            transaction: $transaction,
        );
    }

    /**
     * A signed transaction (JWSTransaction) - from a notification, the App Store Server API or a device.
     *
     * @throws InvalidAppStoreSignedData
     */
    public function verifyTransaction(string $signedTransaction): AppStoreTransaction
    {
        $payload = $this->decode($signedTransaction);
        $environment = $this->assertOurApp($payload['bundleId'] ?? null, null, $payload['environment'] ?? null, checkAppAppleId: false);

        return AppStoreTransaction::fromPayload($payload, $environment);
    }

    /**
     * A signed renewal info (JWSRenewalInfo) - it carries no bundle id, only the environment.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidAppStoreSignedData
     */
    public function verifyRenewalInfo(string $signedRenewalInfo): array
    {
        $payload = $this->decode($signedRenewalInfo);
        self::environment($payload['environment'] ?? null);

        return $payload;
    }

    /**
     * Header, chain, dates, signature - the payload is returned only after all of them passed.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidAppStoreSignedData
     */
    private function decode(string $jws): array
    {
        $segments = explode('.', $jws);

        if (count($segments) !== 3) {
            throw new InvalidAppStoreSignedData('Not a compact JWS.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $segments;

        $header = self::jsonSegment($encodedHeader);
        // The payload is read before the signature check only for `signedDate` - the moment the chain must be valid at
        $unverifiedPayload = self::jsonSegment($encodedPayload);

        if (($header['alg'] ?? null) !== 'ES256') {
            throw new InvalidAppStoreSignedData('Algorithm is not ES256.');
        }

        $x5c = $header['x5c'] ?? null;

        if (!is_array($x5c) || count($x5c) !== 3 || array_is_list($x5c) === false) {
            throw new InvalidAppStoreSignedData('The x5c chain must have exactly 3 certificates.');
        }

        $effectiveAt = self::milliseconds($unverifiedPayload['signedDate'] ?? null)?->getTimestamp() ?? $this->clock->now()->getTimestamp();
        $leafKey = $this->verifyChain($x5c, $effectiveAt);

        $signature = self::base64UrlDecode($encodedSignature);

        if (strlen($signature) !== 64) {
            throw new InvalidAppStoreSignedData('ES256 signature has the wrong length.');
        }

        $verified = openssl_verify($encodedHeader . '.' . $encodedPayload, self::rawToDerSignature($signature), $leafKey, OPENSSL_ALGO_SHA256);

        if ($verified !== 1) {
            throw new InvalidAppStoreSignedData('Signature does not match.');
        }

        return $unverifiedPayload;
    }

    /**
     * @param list<mixed> $x5c
     *
     * @throws InvalidAppStoreSignedData
     */
    private function verifyChain(array $x5c, int $effectiveAt): OpenSSLAsymmetricKey
    {
        if ($this->trustedRoots === []) {
            throw new InvalidAppStoreSignedData('No trusted root certificate.');
        }

        $der = [];

        foreach ($x5c as $encoded) {
            $decoded = is_string($encoded) ? base64_decode($encoded, true) : false;

            if ($decoded === false || $decoded === '') {
                throw new InvalidAppStoreSignedData('x5c holds an invalid certificate.');
            }

            $der[] = $decoded;
        }

        $leaf = self::certificate($der[0]);
        $intermediate = self::certificate($der[1]);
        // x5c[2] itself is never trusted (Apple's own verifier does not even read it - its test vectors carry a root
        // that differs from their test CA byte for byte): the intermediate must be signed by a pinned root
        $root = $this->pinnedIssuerOf($intermediate);
        $intermediateKey = self::publicKey($intermediate);

        if (openssl_x509_verify($leaf, $intermediateKey) !== 1) {
            throw new InvalidAppStoreSignedData('The leaf is not signed by the intermediate.');
        }

        $leafInfo = self::parse($leaf);
        $intermediateInfo = self::parse($intermediate);
        $rootInfo = self::parse($root);

        if (($leafInfo['issuer'] ?? null) !== ($intermediateInfo['subject'] ?? false) || ($intermediateInfo['issuer'] ?? null) !== ($rootInfo['subject'] ?? false)) {
            throw new InvalidAppStoreSignedData('The certificate names do not chain.');
        }

        foreach ([$leafInfo, $intermediateInfo, $rootInfo] as $info) {
            $validFrom = $info['validFrom_time_t'] ?? null;
            $validTo = $info['validTo_time_t'] ?? null;

            if (!is_int($validFrom) || !is_int($validTo) || $effectiveAt < $validFrom || $effectiveAt > $validTo) {
                throw new InvalidAppStoreSignedData('A certificate of the chain is not valid at the signing date.');
            }
        }

        $intermediateExtensions = self::extensions($intermediateInfo);
        $basicConstraints = $intermediateExtensions['basicConstraints'] ?? '';

        if (!is_string($basicConstraints) || str_contains($basicConstraints, 'CA:TRUE') === false) {
            throw new InvalidAppStoreSignedData('The intermediate is not a certificate authority.');
        }

        if (array_key_exists(self::INTERMEDIATE_OID, $intermediateExtensions) === false) {
            throw new InvalidAppStoreSignedData('The intermediate lacks Apple\'s OID.');
        }

        if (array_key_exists(self::LEAF_OID, self::extensions($leafInfo)) === false) {
            throw new InvalidAppStoreSignedData('The leaf lacks Apple\'s OID.');
        }

        $leafKey = self::publicKey($leaf);
        $details = openssl_pkey_get_details($leafKey);

        $ec = is_array($details) ? ($details['ec'] ?? null) : null;

        if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || !is_array($ec) || ($ec['curve_name'] ?? null) !== 'prime256v1') {
            throw new InvalidAppStoreSignedData('The leaf key is not P-256.');
        }

        return $leafKey;
    }

    /**
     * The pinned root that signed the intermediate.
     *
     * @throws InvalidAppStoreSignedData
     */
    private function pinnedIssuerOf(OpenSSLCertificate $intermediate): OpenSSLCertificate
    {
        foreach ($this->trustedRoots as $rootDer) {
            $root = self::certificate($rootDer);

            if (openssl_x509_verify($intermediate, self::publicKey($root)) === 1) {
                return $root;
            }
        }

        throw new InvalidAppStoreSignedData('The chain does not end in a trusted Apple root.');
    }

    /**
     * @throws InvalidAppStoreSignedData
     */
    private function assertOurApp(mixed $bundleId, mixed $appAppleId, mixed $environment, bool $checkAppAppleId = true): StoreEnvironment
    {
        if ($this->bundleId === '' || $bundleId !== $this->bundleId) {
            throw new InvalidAppStoreSignedData('Signed for another app.', wrongApp: true);
        }

        $parsedEnvironment = self::environment($environment);

        if ($checkAppAppleId && $parsedEnvironment === StoreEnvironment::Production) {
            if ($this->appAppleId === '' || (string) (is_scalar($appAppleId) ? $appAppleId : '') !== $this->appAppleId) {
                throw new InvalidAppStoreSignedData('Signed for another app (Apple ID).', wrongApp: true);
            }
        }

        return $parsedEnvironment;
    }

    /**
     * @throws InvalidAppStoreSignedData
     */
    private static function environment(mixed $environment): StoreEnvironment
    {
        return match ($environment) {
            'Production' => StoreEnvironment::Production,
            'Sandbox' => StoreEnvironment::Sandbox,
            // Xcode, LocalTesting: signed by Xcode, not by Apple
            default => throw new InvalidAppStoreSignedData('Environment not accepted.'),
        };
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidAppStoreSignedData
     */
    private static function jsonSegment(string $segment): array
    {
        try {
            $decoded = json_decode(self::base64UrlDecode($segment), true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $exception) {
            throw new InvalidAppStoreSignedData('A JWS segment is not JSON.', previous: $exception);
        }

        if (!is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            throw new InvalidAppStoreSignedData('A JWS segment is not an object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @throws InvalidAppStoreSignedData
     */
    private static function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        if ($decoded === false) {
            throw new InvalidAppStoreSignedData('Invalid base64url.');
        }

        return $decoded;
    }

    /**
     * JWS ES256 signs r || s (32 bytes each), openssl wants an ASN.1 DER SEQUENCE of two INTEGERs.
     */
    private static function rawToDerSignature(string $signature): string
    {
        $integers = '';

        foreach (str_split($signature, 32) as $part) {
            $part = ltrim($part, "\x00");

            if ($part === '' || ord($part[0]) > 0x7F) {
                $part = "\x00" . $part;
            }

            $integers .= "\x02" . chr(strlen($part) & 0xFF) . $part;
        }

        return "\x30" . chr(strlen($integers) & 0xFF) . $integers;
    }

    /**
     * @throws InvalidAppStoreSignedData
     */
    private static function certificate(string $der): OpenSSLCertificate
    {
        $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
        $certificate = openssl_x509_read($pem);

        if ($certificate === false) {
            throw new InvalidAppStoreSignedData('x5c holds an unreadable certificate.');
        }

        return $certificate;
    }

    /**
     * @throws InvalidAppStoreSignedData
     */
    private static function publicKey(OpenSSLCertificate $certificate): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_get_public($certificate);

        if ($key === false) {
            throw new InvalidAppStoreSignedData('A certificate has no readable public key.');
        }

        return $key;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidAppStoreSignedData
     */
    private static function parse(OpenSSLCertificate $certificate): array
    {
        $info = openssl_x509_parse($certificate);

        if ($info === false) {
            throw new InvalidAppStoreSignedData('A certificate cannot be parsed.');
        }

        /** @var array<string, mixed> $info */
        return $info;
    }

    /**
     * @param array<string, mixed> $info
     * @return array<string, mixed>
     */
    private static function extensions(array $info): array
    {
        /** @var array<string, mixed> $extensions */
        $extensions = $info['extensions'] ?? [];

        return $extensions;
    }

    /**
     * @return null|array<string, mixed>
     */
    private static function arrayOrNull(mixed $value): null|array
    {
        if (!is_array($value)) {
            return null;
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    public static function milliseconds(mixed $value): null|\DateTimeImmutable
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return null;
        }

        $seconds = intdiv((int) $value, 1000);
        $date = \DateTimeImmutable::createFromFormat('U', (string) $seconds);

        return $date === false ? null : $date;
    }
}
