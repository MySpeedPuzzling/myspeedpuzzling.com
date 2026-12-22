<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a check-in came through the venue's door (`online_check_in_request.via`, the attendance view's "how they got in").
 * Null on check-ins from before it was recorded. Who opened their personal link never checks in at the venue: the
 * attendance view says "personal link" by itself for them, nothing stores it.
 */
enum VenueCheckInVia: string
{
    // Recognised by their account (a proven place, or a host of the event) - no passcode
    case Account = 'account';
    // Recognised as a device or an account that checked in here before - no passcode
    case RememberedDevice = 'device';
    // The venue's QR code - no passcode
    case VenueQr = 'qr';
    // Typed the passcode
    case Passcode = 'passcode';
    // The door asks nobody for the passcode
    case OpenDoor = 'open';

    /**
     * A check-in that proved something at the door - the passcode, the QR code's key, a remembered device or an account -
     * is one a device or an account may be remembered by. An open door proved nothing: remembered, it would outlive a
     * door tightened later (Most convenient switched to Balanced). A check-in from before `via` was recorded neither.
     */
    public static function remembersBy(null|self $via): bool
    {
        return $via !== null && $via !== self::OpenDoor;
    }

    /**
     * What the door was passed with: the passcode where it was asked, else whatever recognised them
     */
    public static function of(VenueDoorPolicy $policy, VenueDoorProof $proof): self
    {
        if ($policy->asksPasscodeOf($proof)) {
            return self::Passcode;
        }

        return match ($proof) {
            VenueDoorProof::Host, VenueDoorProof::Account => self::Account,
            VenueDoorProof::RememberedDevice => self::RememberedDevice,
            VenueDoorProof::VenueQr => self::VenueQr,
            VenueDoorProof::None => self::OpenDoor,
        };
    }
}
