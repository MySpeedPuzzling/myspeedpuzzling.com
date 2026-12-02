<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling\Apple;

use Firebase\JWT\JWT;
use OpenSSLAsymmetricKey;
use OpenSSLCertificate;

/**
 * A test PKI shaped like Apple's (H §18.1): root → intermediate with OID 1.2.840.113635.100.6.2.1 → leaf with OID
 * 1.2.840.113635.100.6.11.1, P-256 keys, generated per test run - and JWS signed with it. The verifier gets this root
 * through its constructor; production verification is never weakened for it.
 */
final class AppStoreTestPki
{
    private const string CONFIG = <<<'CNF'
[ req ]
distinguished_name = dn
[ dn ]
[ v3_root ]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
subjectKeyIdentifier = hash
[ v3_intermediate ]
basicConstraints = critical,CA:TRUE,pathlen:0
keyUsage = critical,keyCertSign,cRLSign
1.2.840.113635.100.6.2.1 = ASN1:NULL
[ v3_intermediate_without_oid ]
basicConstraints = critical,CA:TRUE,pathlen:0
keyUsage = critical,keyCertSign,cRLSign
[ v3_intermediate_not_ca ]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature
1.2.840.113635.100.6.2.1 = ASN1:NULL
[ v3_leaf ]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature
1.2.840.113635.100.6.11.1 = ASN1:NULL
[ v3_leaf_without_oid ]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature
CNF;

    public OpenSSLCertificate $root;
    public OpenSSLCertificate $intermediate;
    public OpenSSLCertificate $leaf;
    public OpenSSLAsymmetricKey $leafKey;
    private string $configFile;

    public function __construct(
        string $intermediateExtensions = 'v3_intermediate',
        string $leafExtensions = 'v3_leaf',
        int $leafDays = 365,
        string $leafCurve = 'prime256v1',
    ) {
        $this->configFile = (string) tempnam(sys_get_temp_dir(), 'msp-pki');
        file_put_contents($this->configFile, self::CONFIG);

        try {
            $rootKey = self::key();
            $this->root = $this->sign(['commonName' => 'MSP Test Root'], $rootKey, null, $rootKey, 'v3_root', 3650, 1);

            $intermediateKey = self::key();
            $this->intermediate = $this->sign(['commonName' => 'MSP Test Intermediate'], $intermediateKey, $this->root, $rootKey, $intermediateExtensions, 3650, 2);

            $this->leafKey = self::key($leafCurve);
            $this->leaf = $this->sign(['commonName' => 'MSP Test Leaf'], $this->leafKey, $this->intermediate, $intermediateKey, $leafExtensions, $leafDays, 3);
        } finally {
            unlink($this->configFile);
        }
    }

    /**
     * openssl_csr_sign() issues the test certificates from the real clock, so a payload's `signedDate` - the moment
     * the verifier checks the chain at - must come from the real clock too. The one real-time read of these tests.
     */
    public static function realTimestamp(): int
    {
        return time(); // @phpstan-ignore clock.systemTime (the certificates are issued at the real time, see above)
    }

    public function rootDer(): string
    {
        return self::der($this->root);
    }

    /**
     * @param array<string, mixed> $payload
     * @param null|list<string> $x5c base64 DER; null = leaf, intermediate, root
     * @param array<string, string> $header
     */
    public function jws(array $payload, null|array $x5c = null, string $algorithm = 'ES256', array $header = []): string
    {
        $x5c ??= [base64_encode(self::der($this->leaf)), base64_encode(self::der($this->intermediate)), base64_encode($this->rootDer())];

        openssl_pkey_export($this->leafKey, $pem);
        assert(is_string($pem));

        return JWT::encode($payload, $pem, $algorithm, null, ['x5c' => $x5c, ...$header]);
    }

    public static function der(OpenSSLCertificate $certificate): string
    {
        openssl_x509_export($certificate, $pem);
        assert(is_string($pem));

        return (string) base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', $pem) ?? '', true);
    }

    private static function key(string $curve = 'prime256v1'): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
        assert($key instanceof OpenSSLAsymmetricKey);

        return $key;
    }

    /**
     * @param array<string, string> $subject
     */
    private function sign(array $subject, OpenSSLAsymmetricKey $key, null|OpenSSLCertificate $issuer, OpenSSLAsymmetricKey $issuerKey, string $extensions, int $days, int $serial): OpenSSLCertificate
    {
        $options = ['config' => $this->configFile, 'digest_alg' => 'sha256', 'x509_extensions' => $extensions];
        $csr = openssl_csr_new($subject, $key, $options);
        assert($csr !== false && $csr !== true);

        $certificate = openssl_csr_sign($csr, $issuer, $issuerKey, $days, $options, $serial);
        assert($certificate instanceof OpenSSLCertificate);

        return $certificate;
    }
}
