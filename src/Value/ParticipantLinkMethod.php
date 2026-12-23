<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a competition participant got linked to a MySpeedPuzzling account - `competition_participant.connected_via` and
 * `participant_link_log.method` (docs/features/competitions-management/participant-linking.md §3.1). NULL on a linked
 * row = linked before this was recorded.
 */
enum ParticipantLinkMethod: string
{
    // "I'm going" made or revived the player's own row
    case SelfJoin = 'self_join';
    // The player picked an unlinked name from the organiser's list (open claim policy)
    case Claim = 'claim';
    // The organiser approved the player's request
    case ClaimApproved = 'claim_approved';
    // The player opened the personal claim link the organiser handed them
    case ClaimLink = 'claim_link';
    // The player opened the online competition's personal link signed in (compete_connect)
    case OnlineLink = 'online_link';
    // The organiser linked the person in the participants sheet
    case Organiser = 'organiser';
    // The organiser's import file named the player
    case Import = 'import';
    // The player joined an online round through the event's join link signed in (join-link.md §3.4)
    case JoinLink = 'join_link';
    // The player accepted a co-puzzler pick of somebody who joined through the join link (join-link.md D5)
    case JoinInvite = 'join_invite';
    // Signed in at the online venue, the player said "Yes, I'm …" to a free name of the list matching their profile name
    // (VenueDoorSignedIn::PickOrJoin, venue.md §3). A picked name like `claim` - nobody's proof: the check-in confirms
    // their personal link, which is what recognises them at the next check-in
    case VenueMatch = 'venue_match';

    /**
     * Somebody or something besides the player says who they are: the organiser, a personal link, or the row is the
     * player's own. A name picked from the list (`claim`) is nobody's proof - and neither is NULL, a link from before this
     * was recorded (TimeProposalOwnership, the league plan's "Your puzzle").
     */
    public function isConfirmed(): bool
    {
        return match ($this) {
            self::Claim, self::VenueMatch => false,
            self::SelfJoin, self::ClaimApproved, self::ClaimLink, self::OnlineLink, self::Organiser, self::Import, self::JoinLink, self::JoinInvite => true,
        };
    }

    /**
     * The player linked the row themselves - the import says so when it keeps the link (participant-linking.md §7.3)
     */
    public function isThePlayersOwn(): bool
    {
        return match ($this) {
            self::SelfJoin, self::Claim, self::ClaimApproved, self::ClaimLink, self::OnlineLink, self::JoinLink, self::JoinInvite, self::VenueMatch => true,
            self::Organiser, self::Import => false,
        };
    }
}
