<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use AsyncAws\Core\Configuration;
use AsyncAws\S3\S3Client;
use LogicException;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\OnlineMediaStoreLocation;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The object stores online competition evidence goes to (docs/features/online-competitions/README.md §5.11, venue.md §6):
 * - dedicated = the online media's own bucket (ONLINE_MEDIA_PRIMARY_*: Cloudflare R2, created in the `eu` jurisdiction,
 *   `https://<account>.eu.r2.cloudflarestorage.com`) - optional: an empty ONLINE_MEDIA_PRIMARY_ENDPOINT = none, and
 *   new uploads go to the site's bucket as they always did. One endpoint for the browser and the server (it is public).
 *   Set only in part (an endpoint without its bucket or keys, or a bucket / key without the endpoint) = none, logged as
 *   critical once when this service is built (once per worker process): the evidence goes on to the site's bucket - it
 *   must never fail for the time-lapse's store - and the time-lapse is off (OnlineTimelapseSettings needs hasDedicated()).
 * - uploadStore() = where a new upload goes: the dedicated bucket while it is configured, else the primary. A row keeps
 *   the store it was made for (OnlineMediaStore), so configuring the dedicated bucket never sends an older row's reads,
 *   prune or deletion anywhere else - the site's bucket stays configured for them.
 * - primary = the site's own bucket (S3_*). The server talks to it through the site's S3Client (S3_ENDPOINT, inside the
 *   network); presigned URLs are made for its public endpoint (ONLINE_MEDIA_PUBLIC_ENDPOINT), because a browser must
 *   reach them - production's Hetzner endpoint is both, the local Garage is `garage:3900` inside and the host port outside.
 * - secondary = an optional self-hosted S3-compatible store (Garage / SeaweedFS) taking uploads while the primary is
 *   down (ONLINE_MEDIA_SECONDARY_*; no endpoint = none). One endpoint for both: it is public.
 * - serverLocation(): where a service inside the network reads an object by a presigned URL - the CV worker of the
 *   completeness check (Phase 3, OnlineCvInputs): the primary's own endpoint (S3_ENDPOINT, `garage:3900` locally - the
 *   browser's host port means nothing inside the network), the secondary's one endpoint; serverHosts() = their hosts as
 *   the presigned URLs name them (`bucket.host` for a store addressed by host, no `:443` / `:80`), the only ones a URL
 *   handed to the worker may name (the worker's own allowlist, ONLINE_CV_ALLOWED_HOSTS, is the same).
 * Configuration only - no request is made here.
 */
final readonly class OnlineMediaStores
{
    private const string CLOUDFLARE_EU_HOST = '.eu.r2.cloudflarestorage.com';

    private OnlineMediaStoreLocation $primaryPublic;
    private OnlineMediaStoreLocation $primaryServer;
    private null|OnlineMediaStoreLocation $secondary;
    private null|S3Client $secondaryClient;
    private null|OnlineMediaStoreLocation $dedicated;
    private null|S3Client $dedicatedClient;
    // ONLINE_MEDIA_PRIMARY_* set only in part: what is missing (logged as critical once, the bucket counts as none)
    private null|string $dedicatedProblem;

    public function __construct(
        private S3Client $primaryClient,
        string $primaryRegion,
        string $primaryBucket,
        string $primaryAccessKey,
        #[\SensitiveParameter]
        string $primarySecretKey,
        string $primaryPublicEndpoint,
        string $secondaryEndpoint,
        string $secondaryRegion,
        string $secondaryBucket,
        string $secondaryAccessKey,
        #[\SensitiveParameter]
        string $secondarySecretKey,
        bool $secondaryPathStyle,
        HttpClientInterface $httpClient,
        LoggerInterface $logger,
        // How the server reaches the primary (S3_ENDPOINT) - empty: the public endpoint (production: one for both)
        string $primaryServerEndpoint = '',
        // The online media's own bucket (ONLINE_MEDIA_PRIMARY_*) - an empty endpoint = none
        string $dedicatedEndpoint = '',
        string $dedicatedRegion = '',
        string $dedicatedBucket = '',
        string $dedicatedAccessKey = '',
        #[\SensitiveParameter]
        string $dedicatedSecretKey = '',
        bool $dedicatedPathStyle = true,
        // Where a configuration error is said - the app's channel (`object_storage`, the S3 clients' own, never reaches
        // Sentry - config/packages/prod/monolog.php)
        null|LoggerInterface $configurationLogger = null,
    ) {
        $this->primaryPublic = new OnlineMediaStoreLocation(
            endpoint: $primaryPublicEndpoint,
            region: $primaryRegion,
            bucket: $primaryBucket,
            accessKey: $primaryAccessKey,
            secretKey: $primarySecretKey,
        );
        $this->primaryServer = trim($primaryServerEndpoint) === '' ? $this->primaryPublic : new OnlineMediaStoreLocation(
            endpoint: trim($primaryServerEndpoint),
            region: $primaryRegion,
            bucket: $primaryBucket,
            accessKey: $primaryAccessKey,
            secretKey: $primarySecretKey,
        );

        $dedicated = self::dedicatedStore(
            $dedicatedEndpoint,
            $dedicatedRegion,
            $dedicatedBucket,
            $dedicatedAccessKey,
            $dedicatedSecretKey,
            $dedicatedPathStyle,
            $httpClient,
            $logger,
        );
        $this->dedicated = $dedicated[0];
        $this->dedicatedClient = $dedicated[1];
        $this->dedicatedProblem = $dedicated[2];

        if ($this->dedicatedProblem !== null) {
            // Once per build of this service (a worker process): Sentry hears of it; nothing fails on it
            ($configurationLogger ?? $logger)->critical('The online media\'s own bucket is configured only in part - the evidence goes to the site\'s bucket, the time-lapse is off', [
                'problem' => $this->dedicatedProblem,
            ]);
        }

        if (trim($secondaryEndpoint) === '') {
            $this->secondary = null;
            $this->secondaryClient = null;

            return;
        }

        $this->secondary = new OnlineMediaStoreLocation(
            endpoint: trim($secondaryEndpoint),
            region: $secondaryRegion !== '' ? $secondaryRegion : 'us-east-1',
            bucket: $secondaryBucket,
            accessKey: $secondaryAccessKey,
            secretKey: $secondarySecretKey,
            pathStyle: $secondaryPathStyle,
        );

        // Built once, makes no request until used - the same short-timeout HTTP client as the site's own S3Client
        $this->secondaryClient = new S3Client([
            Configuration::OPTION_REGION => $this->secondary->region,
            Configuration::OPTION_ENDPOINT => $this->secondary->endpoint,
            Configuration::OPTION_ACCESS_KEY_ID => $this->secondary->accessKey,
            Configuration::OPTION_SECRET_ACCESS_KEY => $this->secondary->secretKey,
            Configuration::OPTION_PATH_STYLE_ENDPOINT => $this->secondary->pathStyle ? 'true' : 'false',
        ], null, $httpClient, $logger);
    }

    public function hasSecondary(): bool
    {
        return $this->secondary !== null;
    }

    public function hasDedicated(): bool
    {
        return $this->dedicated !== null;
    }

    /**
     * The own bucket is Cloudflare R2's storage restricted to the EU (the `eu` jurisdiction, venue.md §6) - the only one
     * the privacy policy names with Cloudflare and the EU (LegalTextTwigExtension). Its endpoint says so; a bucket of
     * another jurisdiction cannot be reached through it.
     */
    public function isDedicatedInCloudflareEu(): bool
    {
        $host = $this->dedicated !== null ? self::hostOf($this->dedicated->endpoint) : null;

        return $host !== null && str_ends_with($host, self::CLOUDFLARE_EU_HOST);
    }

    /**
     * ONLINE_MEDIA_PRIMARY_* set only in part - what is missing, or null
     */
    public function dedicatedProblem(): null|string
    {
        return $this->dedicatedProblem;
    }

    /**
     * Where a new evidence upload goes (before the circuit breaker sends it to the second store): the online media's own
     * bucket while it is configured, else the site's - also with the own bucket set only in part (logged once at the
     * build): evidence never fails for it. A time-lapse chunk goes only to the own bucket (RegisterOnlineMediaHandler).
     */
    public function uploadStore(): OnlineMediaStore
    {
        return $this->dedicated !== null ? OnlineMediaStore::Dedicated : OnlineMediaStore::Primary;
    }

    /**
     * The store can be reached with this configuration - a row of a store that is not (any more) is left alone by the
     * prune, the sweeps and the deletions, with a warning
     */
    public function isConfigured(OnlineMediaStore $store): bool
    {
        return match ($store) {
            OnlineMediaStore::Primary => true,
            OnlineMediaStore::Secondary => $this->secondary !== null,
            OnlineMediaStore::Dedicated => $this->dedicated !== null,
        };
    }

    /**
     * Every store of this configuration - the primary always (older rows live there)
     *
     * @return list<OnlineMediaStore>
     */
    public function configured(): array
    {
        return array_values(array_filter(OnlineMediaStore::cases(), $this->isConfigured(...)));
    }

    /**
     * Where a browser reaches the store - what presigned URLs are made for
     */
    public function publicLocation(OnlineMediaStore $store): OnlineMediaStoreLocation
    {
        return match ($store) {
            OnlineMediaStore::Primary => $this->primaryPublic,
            OnlineMediaStore::Secondary => $this->secondary ?? throw new LogicException('No second store for online media is configured.'),
            OnlineMediaStore::Dedicated => $this->dedicated ?? throw new LogicException('No own bucket for online media is configured (ONLINE_MEDIA_PRIMARY_*).'),
        };
    }

    /**
     * Where a service inside the network (the CV worker) reaches the store - what its presigned URLs are made for
     */
    public function serverLocation(OnlineMediaStore $store): OnlineMediaStoreLocation
    {
        return match ($store) {
            OnlineMediaStore::Primary => $this->primaryServer,
            OnlineMediaStore::Secondary => $this->secondary ?? throw new LogicException('No second store for online media is configured.'),
            OnlineMediaStore::Dedicated => $this->dedicated ?? throw new LogicException('No own bucket for online media is configured (ONLINE_MEDIA_PRIMARY_*).'),
        };
    }

    /**
     * The `host[:port]` of every configured store as its presigned URLs for serverLocation() name it
     * (OnlineMediaStoreLocation::urlHost(): lower case, no port of the scheme's own, `bucket.host` for a store addressed
     * by host) - the only hosts a URL handed to the CV worker may have, and what its ONLINE_CV_ALLOWED_HOSTS must hold
     *
     * @return list<string>
     */
    public function serverHosts(): array
    {
        $hosts = [];

        foreach ([$this->primaryServer, $this->dedicated, $this->secondary] as $location) {
            $host = $location?->urlHost();
            $host = $host === null ? null : strtolower($host);

            if ($host !== null && !in_array($host, $hosts, true)) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    /**
     * `host[:port]` of a URL, lower case, the port only when it is not the scheme's own (`https://host:443/…` is
     * `host`, like the presigned URLs name it) - null when it is no URL
     */
    public static function hostOf(string $url): null|string
    {
        $parts = parse_url($url);

        if ($parts === false || !isset($parts['host']) || $parts['host'] === '') {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $port = $parts['port'] ?? null;

        if ($port === null || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            return strtolower($parts['host']);
        }

        return strtolower($parts['host']) . ':' . $port;
    }

    /**
     * How the server reaches the store (HEAD, DELETE, the bucket's CORS)
     */
    public function client(OnlineMediaStore $store): S3Client
    {
        return match ($store) {
            OnlineMediaStore::Primary => $this->primaryClient,
            OnlineMediaStore::Secondary => $this->secondaryClient ?? throw new LogicException('No second store for online media is configured.'),
            OnlineMediaStore::Dedicated => $this->dedicatedClient ?? throw new LogicException('No own bucket for online media is configured (ONLINE_MEDIA_PRIMARY_*).'),
        };
    }

    public function bucket(OnlineMediaStore $store): string
    {
        return $this->publicLocation($store)->bucket;
    }

    /**
     * The online media's own bucket and its client - none for an empty endpoint; an endpoint without its bucket or keys
     * is none plus the problem (a half-done configuration must not silently keep uploads in the site's bucket)
     *
     * @return array{0: null|OnlineMediaStoreLocation, 1: null|S3Client, 2: null|string}
     */
    private static function dedicatedStore(
        string $endpoint,
        string $region,
        string $bucket,
        string $accessKey,
        #[\SensitiveParameter]
        string $secretKey,
        bool $pathStyle,
        HttpClientInterface $httpClient,
        LoggerInterface $logger,
    ): array {
        $missing = array_keys(array_filter([
            'ONLINE_MEDIA_PRIMARY_ENDPOINT' => trim($endpoint) === '',
            'ONLINE_MEDIA_PRIMARY_BUCKET' => trim($bucket) === '',
            'ONLINE_MEDIA_PRIMARY_ACCESS_KEY' => trim($accessKey) === '',
            'ONLINE_MEDIA_PRIMARY_SECRET_KEY' => trim($secretKey) === '',
        ]));

        // All four empty = no own bucket (region and path style alone say nothing)
        if (count($missing) === 4) {
            return [null, null, null];
        }

        if ($missing !== []) {
            return [null, null, 'The own bucket for online media is set only in part - empty: ' . implode(', ', $missing) . '.'];
        }

        $location = new OnlineMediaStoreLocation(
            endpoint: trim($endpoint),
            // R2 signs for the region `auto`
            region: trim($region) !== '' ? trim($region) : 'auto',
            bucket: trim($bucket),
            accessKey: trim($accessKey),
            secretKey: trim($secretKey),
            pathStyle: $pathStyle,
        );

        // Built once, makes no request until used - the same short-timeout HTTP client as the site's own S3Client
        $client = new S3Client([
            Configuration::OPTION_REGION => $location->region,
            Configuration::OPTION_ENDPOINT => $location->endpoint,
            Configuration::OPTION_ACCESS_KEY_ID => $location->accessKey,
            Configuration::OPTION_SECRET_ACCESS_KEY => $location->secretKey,
            Configuration::OPTION_PATH_STYLE_ENDPOINT => $location->pathStyle ? 'true' : 'false',
        ], null, $httpClient, $logger);

        return [$location, $client, null];
    }
}
