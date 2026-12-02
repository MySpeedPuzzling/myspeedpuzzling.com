<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\NativeBrowserTicket;

/**
 * One-time tickets of the apps' system-browser hand-off (docs/features/mobile-apps/native-chrome.md WP13; the pattern of
 * NativeAuthHandoffStore): a download or a print page of a signed-in player opens in the system browser, which has no
 * session - the WebView mints a ticket for exactly that URL, the browser redeems it once, within 60 seconds. Only
 * sha256(ticket) is the cache key; `expiresAt` is checked against the app clock on top of the cache expiry.
 */
final readonly class NativeBrowserTicketStore
{
    public const int TTL_SECONDS = 60;

    public function __construct(
        private CacheItemPoolInterface $socialLoginStateCache,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return string the ticket (64 hex characters, 256 bits)
     */
    public function issue(string $userIdentifier, string $path): string
    {
        $ticket = bin2hex(random_bytes(32));

        $item = $this->socialLoginStateCache->getItem(self::key($ticket));
        $item->set(new NativeBrowserTicket($userIdentifier, $path, $this->clock->now()->modify('+' . self::TTL_SECONDS . ' seconds')));
        $item->expiresAfter(self::TTL_SECONDS);
        $this->socialLoginStateCache->save($item);

        return $ticket;
    }

    /**
     * The ticket's content, gone from the store from now on; null for an unknown, used or expired ticket.
     */
    public function redeem(string $ticket): null|NativeBrowserTicket
    {
        if (preg_match('/^[a-f0-9]{64}$/', $ticket) !== 1) {
            return null;
        }

        $item = $this->socialLoginStateCache->getItem(self::key($ticket));
        $payload = $item->isHit() ? $item->get() : null;

        if (!$payload instanceof NativeBrowserTicket || $this->socialLoginStateCache->deleteItem(self::key($ticket)) === false) {
            return null;
        }

        return $payload->expiresAt > $this->clock->now() ? $payload : null;
    }

    private static function key(string $ticket): string
    {
        return 'native_browser_ticket_' . hash('sha256', $ticket);
    }
}
