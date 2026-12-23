<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * "Who is your partner?" is the answer to the check-in's first POST (venue.md "As built: A1", "The partner step asks only
 * who plays in a pair"): that POST passed the robot check and the door (OnlineVenueAttempts). The partner step sends the
 * same form once more - Turnstile's token is used up, and the hall's address must not pay the door's limit twice for one
 * check-in. So the first POST leaves a pass for this form (its secret, VenueCheckInRepeat::FORM_FIELD), this event and
 * exactly what it was asked for (the typed name or the signed-in player, and "instead of" whom) for TTL_SECONDS, and the
 * next POST of the very same form that gets past the cheap checks takes it: **once** - taken = gone, whatever the POST
 * comes to, and nothing renews it. Without it (another name, too late, used, the cache down) the POST is checked in full:
 * the partner step carries the robot check's widget too, so an honest person is never stuck. The handler checks the
 * passcode again under the lock either way, and naming partners keeps its own limits. Kept in `cache.app` under the hash
 * of the form's secret (the cache logs its keys).
 */
readonly final class VenuePartnerStepPass
{
    public const int TTL_SECONDS = 600;
    private const string KEY_PREFIX = 'online_venue_partner_step.';

    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function remember(string $formKey, string $venueId, string $competitionId, null|string $playerId, string $typedName, string $insteadOf): void
    {
        $key = self::keyOf($formKey);
        $this->cache->delete($key);
        $this->cache->get($key, static function (ItemInterface $item) use ($venueId, $competitionId, $playerId, $typedName, $insteadOf): string {
            $item->expiresAfter(self::TTL_SECONDS);

            return self::whoOf($venueId, $competitionId, $playerId, $typedName, $insteadOf);
        });
    }

    /**
     * Whether this form holds a pass for exactly this - and the pass is gone afterwards either way (one use)
     */
    public function take(string $formKey, string $venueId, string $competitionId, null|string $playerId, string $typedName, string $insteadOf): bool
    {
        if ($formKey === '') {
            return false;
        }

        $key = self::keyOf($formKey);
        $held = $this->cache->get($key, static function (ItemInterface $item, bool &$save): string {
            $save = false;

            return '';
        });

        if ($held === '') {
            return false;
        }

        $this->cache->delete($key);

        return hash_equals($held, self::whoOf($venueId, $competitionId, $playerId, $typedName, $insteadOf));
    }

    private static function keyOf(string $formKey): string
    {
        return self::KEY_PREFIX . hash('sha256', $formKey);
    }

    private static function whoOf(string $venueId, string $competitionId, null|string $playerId, string $typedName, string $insteadOf): string
    {
        return hash('sha256', implode("\n", [
            strtolower($venueId),
            strtolower($competitionId),
            $playerId !== null ? 'player:' . strtolower($playerId) : 'name:' . VenueCheckInRepeat::normalized($typedName),
            'instead_of:' . VenueCheckInRepeat::normalized($insteadOf),
        ]));
    }
}
