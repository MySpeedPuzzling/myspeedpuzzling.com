<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which devices of a participant's personal link were paired with a code (docs/features/online-competitions/venue.md
 * §4) - the server's own record: the device that showed the code and the one that typed it, written when the code was
 * used (OnlinePairingCode). Never what a page says about itself. Two devices belong together when a chain of codes
 * links them (A paired B, B paired C).
 */
final readonly class OnlineDevicePairs
{
    /**
     * @param list<array{string, string}> $pairs the device that showed the code, the device that typed it - as paired
     */
    public function __construct(
        public array $pairs,
    ) {
    }

    /**
     * The other devices it belongs together with
     *
     * @return list<string>
     */
    public function partnersOf(string $deviceId): array
    {
        $group = [$deviceId => true];

        do {
            $size = count($group);

            foreach ($this->pairs as [$shown, $typed]) {
                if (isset($group[$shown]) || isset($group[$typed])) {
                    $group[$shown] = true;
                    $group[$typed] = true;
                }
            }
        } while (count($group) > $size);

        unset($group[$deviceId]);

        // PHP turns a numeric key into an int
        return array_map(strval(...), array_keys($group));
    }

    /**
     * May the device compete in a pairing in an entry? It was paired with a code - with one of the entry's devices
     * already in a pairing, when there are any
     *
     * @param list<string> $deviceIds the entry's devices in a pairing
     */
    public function admits(string $deviceId, array $deviceIds): bool
    {
        $partners = $this->partnersOf($deviceId);

        if ($partners === []) {
            return false;
        }

        return $deviceIds === [] || in_array($deviceId, $deviceIds, true) || array_intersect($partners, $deviceIds) !== [];
    }
}
