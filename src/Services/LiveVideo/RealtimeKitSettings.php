<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Cloudflare RealtimeKit app of the live video (docs/features/online-competitions/venue.md §2.3) - the
 * REALTIMEKIT_* env vars: the account, the app (production and the sandbox have one each) and an API token with the
 * "Realtime Admin" permission. All three set = RealtimeKit can be used; any of them empty = it cannot (the committed
 * default). Never logged, never sent to a browser: browsers get keys of one participant (RealtimeKitKeys).
 */
final readonly class RealtimeKitSettings
{
    public const string API_BASE = 'https://api.cloudflare.com/client/v4';

    private string $accountId;
    private string $appId;
    private string $apiToken;

    public function __construct(
        #[Autowire(env: 'default::REALTIMEKIT_ACCOUNT_ID')]
        null|string $accountId = null,
        #[Autowire(env: 'default::REALTIMEKIT_APP_ID')]
        null|string $appId = null,
        #[Autowire(env: 'default::REALTIMEKIT_API_TOKEN')]
        #[\SensitiveParameter]
        null|string $apiToken = null,
    ) {
        $this->accountId = trim($accountId ?? '');
        $this->appId = trim($appId ?? '');
        $this->apiToken = trim($apiToken ?? '');
    }

    public function isAvailable(): bool
    {
        return $this->accountId !== '' && $this->appId !== '' && $this->apiToken !== '';
    }

    /**
     * The base of every call of the app: `…/accounts/{account}/realtime/kit/{app}`
     */
    public function appUrl(): string
    {
        return self::API_BASE . '/accounts/' . rawurlencode($this->accountId) . '/realtime/kit/' . rawurlencode($this->appId);
    }

    public function apiToken(): string
    {
        return $this->apiToken;
    }
}
