<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * "Who is your partner?" is the answer to the check-in's first POST (venue.md "As built: A1", "The partner step asks only
 * who plays in a pair"): that POST passed the robot check and the door (OnlineVenueAttempts). The partner step sends the
 * same form once more - Turnstile's token is used up, and the hall's address must not pay the door's limit twice for one
 * check-in. So the first POST leaves a pass for this form (its secret, VenueCheckInRepeat::FORM_FIELD), this event and this
 * person (the typed name, or the signed-in player) for TTL_SECONDS, and the next POST of the very same form spares both.
 * The handler checks the passcode again under the lock either way, and naming partners keeps its own limits. Another name
 * typed meanwhile = no pass: the full check again. Kept in `cache.app` under the hash of the form's secret (the cache logs
 * its keys); forgotten once the check-in is through.
 */
readonly final class VenuePartnerStepPass
{
    public const int TTL_SECONDS = 600;
    private const string KEY_PREFIX = 'online_venue_partner_step.';

    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function remember(string $formKey, string $venueId, string $competitionId, null|string $playerId, string $typedName): void
    {
        $key = self::keyOf($formKey);
        $this->cache->delete($key);
        $this->cache->get($key, static function (ItemInterface $item) use ($venueId, $competitionId, $playerId, $typedName): string {
            $item->expiresAfter(self::TTL_SECONDS);

            return self::whoOf($venueId, $competitionId, $playerId, $typedName);
        });
    }

    public function holds(string $formKey, string $venueId, string $competitionId, null|string $playerId, string $typedName): bool
    {
        if ($formKey === '') {
            return false;
        }

        $held = $this->cache->get(self::keyOf($formKey), static function (ItemInterface $item, bool &$save): string {
            $save = false;

            return '';
        });

        return $held !== '' && hash_equals($held, self::whoOf($venueId, $competitionId, $playerId, $typedName));
    }

    public function forget(string $formKey): void
    {
        $this->cache->delete(self::keyOf($formKey));
    }

    private static function keyOf(string $formKey): string
    {
        return self::KEY_PREFIX . hash('sha256', $formKey);
    }

    private static function whoOf(string $venueId, string $competitionId, null|string $playerId, string $typedName): string
    {
        return hash('sha256', implode("\n", [
            strtolower($venueId),
            strtolower($competitionId),
            $playerId !== null ? 'player:' . strtolower($playerId) : 'name:' . VenueCheckInRepeat::normalized($typedName),
        ]));
    }
}
