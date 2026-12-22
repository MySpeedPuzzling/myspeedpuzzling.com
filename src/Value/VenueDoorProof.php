<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What makes the venue recognise somebody at its door (VenueDoor) - the strongest one they bring. Recognised = anything
 * but None; with the passcode asked of strangers only (VenueDoorPasscode::Strangers) they type none. It replaces the
 * passcode only: the name rules of CheckInToVenue stay as they are.
 */
enum VenueDoorProof: string
{
    // A host or organiser of the event: never at the door
    case Host = 'host';
    // Signed in and linked to a going place of this event whose link is proven (CompetitionParticipant::isProvenToBeThePlayers())
    case Account = 'account';
    // A device that checked in here before (a guest's signed cookie), or an account that did - within the days the door
    // remembers, since nobody forgot the devices, and the check-in not taken back
    case RememberedDevice = 'device';
    // The venue's QR code: its door key (VenueDoorKeys), while the door lets it stand for the passcode
    case VenueQr = 'qr';
    case None = 'none';
}
