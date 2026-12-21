<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Value\OnlineToken;

/**
 * The online venue's door key (docs/features/online-competitions/venue.md §3 "As built: the door"): the secret its QR code
 * carries (`/play/{slug}?k=<key>`), so who scans it needs no passcode where the door lets the QR code stand for it
 * (VenueDoorPolicy::qrCounts()). Its own secret, never the passcode: made from the venue's id and its `doorKeySeed` with
 * the app's secret, so the database alone holds no key - and nothing is written to show the QR code again. A new seed
 * (a new passcode, closing, "Make a new QR code") = a new key; an old photo of the code opens nothing. 22 characters of
 * the personal links' alphabet (OnlineToken), compared in constant time; nothing typed or empty ever matches.
 */
final readonly class VenueDoorKeys
{
    public const string QUERY_PARAMETER = 'k';

    public function __construct(
        private string $kernelSecret,
    ) {
    }

    public function keyOf(OnlineVenue $venue): string
    {
        $bytes = hash_hmac('sha256', 'online-venue-door|' . $venue->id->toString() . '|' . ($venue->doorKeySeed ?? ''), $this->kernelSecret, true);

        return OnlineToken::fromBytes(substr($bytes, 0, 16));
    }

    /**
     * The venue's address ($address = its `/play/{slug}`) as its QR code carries it
     */
    public function addressWithKey(OnlineVenue $venue, string $address): string
    {
        return $address . '?' . self::QUERY_PARAMETER . '=' . $this->keyOf($venue);
    }

    public function matches(OnlineVenue $venue, null|string $key): bool
    {
        return $key !== null && OnlineToken::looksValid($key) && hash_equals($this->keyOf($venue), $key);
    }
}
