<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\OnlineVenue;
use SpeedPuzzling\Web\Value\VenueAttempt;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The online venue's door and its limits (docs/features/online-competitions/venue.md §3), one answer per attempt:
 * - **Wrong passcodes per address** (`online_venue_wrong`, strict): once spent, that address waits - also with the right
 *   passcode, otherwise the next answer would tell a guesser they found it.
 * - **Everything else per address** (`online_venue_ip`, wide): a hall of people behind one connection checks in within
 *   minutes before the start.
 * - **Wrong passcodes per venue** (`online_venue_venue`): never refuses anybody - guessing from many addresses must not
 *   lock a hall out - but it is worth a person's look, so running out is logged as a warning, once per
 *   window (a fixed one - see config/packages/rate_limiter.php).
 * - **Check-ins that name partners** (venue-parts.md §9): they put somebody else into a pair, may make people nobody had on
 *   the list, and the answer tells a partner who is clear from one a host has to confirm.
 *   `online_venue_partners` per device - a player's account or the signed number of its cookie - stops one device before it
 *   uses up its hall's room; the devices without either share `online_venue_partners_unknown` per address. Anybody gets a
 *   new number with a new form, so what really ends is the address: `online_venue_partners_ip` its forms.
 *   `online_venue_partners_people`, the people of them (the person and whoever the form made), **never refuses anybody**: once
 *   it is used up the names make no new people - the person is let in alone and a host confirms the partners
 *   (roomForNewPeople()). One prankster must not stop a hall from naming its partners.
 * An address is the client's IP; of IPv6 the /64 network, which one connection holds as a whole.
 *
 * A closed check-in answers like a wrong passcode whatever was typed, and counts as an ordinary attempt: people who type the
 * right passcode a few minutes early are not guessing, and counting only the wrong ones would tell the two apart.
 * A late time (attemptLateTime()) never asks whether check-in is open - closing it stops only new arrivals - so its wrong
 * passcodes always count as wrong ones.
 */
readonly final class OnlineVenueAttempts
{
    public function __construct(
        private RateLimiterFactoryInterface $onlineVenueWrongLimiter,
        private RateLimiterFactoryInterface $onlineVenueIpLimiter,
        private RateLimiterFactoryInterface $onlineVenueVenueLimiter,
        private RateLimiterFactoryInterface $onlineVenuePartnersLimiter,
        private RateLimiterFactoryInterface $onlineVenuePartnersUnknownLimiter,
        private RateLimiterFactoryInterface $onlineVenuePartnersIpLimiter,
        private RateLimiterFactoryInterface $onlineVenuePartnersPeopleLimiter,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The passcode as the ticket of a check-in that names no event yet - refused while check-in is closed
     */
    public function attempt(OnlineVenue $venue, string $passcode, null|string $clientIp): VenueAttempt
    {
        return $this->attemptDoor($venue, $venue->passcodeMatches($passcode), $clientIp);
    }

    /**
     * The passcode as the ticket of a late time (send your time, venue-parts.md §5 "As built: late times"): whether
     * check-in is open does not matter - each round's "Allow late times" says whether it takes one (Jan, 2026-12-23)
     */
    public function attemptLateTime(OnlineVenue $venue, string $passcode, null|string $clientIp): VenueAttempt
    {
        return $this->counted($venue, true, $venue->passcodeMatches($passcode), $clientIp);
    }

    /**
     * The check-in's door (VenueDoor::opens()): $right = what the person brought opens it - the passcode where it is
     * asked. A wrong door key arrives here as a missing passcode, so it counts as a wrong one.
     */
    public function attemptDoor(OnlineVenue $venue, bool $right, null|string $clientIp): VenueAttempt
    {
        return $this->counted($venue, $venue->isOpen, $right, $clientIp);
    }

    /**
     * $open = the door takes anybody now; closed, a right passcode counts as an ordinary attempt and is refused
     */
    private function counted(OnlineVenue $venue, bool $open, bool $right, null|string $clientIp): VenueAttempt
    {
        $address = self::addressOf($clientIp);
        $wrong = $this->onlineVenueWrongLimiter->create($address);

        if ($wrong->consume(0)->getRemainingTokens() < 1) {
            return VenueAttempt::TooMany;
        }

        if ($open && $right === false) {
            $wrong->consume();
            $ofVenue = $this->onlineVenueVenueLimiter->create($venue->id->toString())->consume();

            // Exactly the attempt that used up the last one - not every one after it
            if ($ofVenue->isAccepted() && $ofVenue->getRemainingTokens() === 0) {
                $this->logger->warning('Online venue: many wrong passcodes from many addresses - somebody may be guessing', [
                    'venueId' => $venue->id->toString(),
                    'limit' => $ofVenue->getLimit(),
                ]);
            }

            return VenueAttempt::Door;
        }

        if ($this->onlineVenueIpLimiter->create($address)->consume()->isAccepted() === false) {
            return VenueAttempt::TooMany;
        }

        return $open ? VenueAttempt::Passed : VenueAttempt::Door;
    }

    /**
     * After attempt(): a check-in that names partners - false = too many of them. What it came to: partnersCame()
     */
    public function namesPartners(null|string $playerId, null|string $deviceKey, null|string $clientIp): bool
    {
        $address = self::addressOf($clientIp);
        $device = $playerId ?? $deviceKey;
        $ofDevice = $device !== null
            ? $this->onlineVenuePartnersLimiter->create(hash('sha256', $device))
            : $this->onlineVenuePartnersUnknownLimiter->create($address);

        // The device first: one that goes on and on never uses up the room of the hall around it
        return $ofDevice->consume()->isAccepted()
            && $this->onlineVenuePartnersIpLimiter->create($address)->consume()->isAccepted();
    }

    /**
     * How many people nobody has on the list the partners' names of a form from this address may still make
     */
    public function roomForNewPeople(null|string $clientIp): int
    {
        return $this->onlineVenuePartnersPeopleLimiter->create(self::addressOf($clientIp))->consume(0)->getRemainingTokens();
    }

    /**
     * The check-in is made: the person and the new people of their form. It may go over what is left of the address' room -
     * the person always gets in - and uses it up then
     */
    public function partnersCame(null|string $clientIp, int $people): void
    {
        $room = $this->onlineVenuePartnersPeopleLimiter->create(self::addressOf($clientIp));
        $left = $room->consume(0)->getRemainingTokens();

        if ($left > 0) {
            $room->consume(min($people, $left));
        }
    }

    public static function addressOf(null|string $clientIp): string
    {
        if ($clientIp === null || filter_var($clientIp, FILTER_VALIDATE_IP) === false) {
            return 'unknown';
        }

        return IpUtils::anonymize($clientIp, 0, 8);
    }
}
