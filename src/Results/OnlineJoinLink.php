<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * An event's join link as its organiser hands it out (OnlineJoinLinks, templates/online_rounds/_join_link.html.twig)
 */
readonly final class OnlineJoinLink
{
    public function __construct(
        // Null = the join link is off
        public null|string $url,
        // Its QR code as an <svg>
        public null|string $qr,
        // Who came through it (CountOnlineJoiners)
        public int $joined,
        // What the venue's door makes of the link (VenueDoor::joinLinkNote())
        public null|string $doorNote,
    ) {
    }
}
