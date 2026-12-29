<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Results\OnlineJoinLink;
use SpeedPuzzling\Web\Services\NameTagQrCode;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The event's join link for the card its organiser hands it out from (the Overview, Online timing): its address and its
 * QR code. No statement - who joined and what the door says are read by the page.
 */
readonly final class OnlineJoinLinks
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private NameTagQrCode $qrCode,
    ) {
    }

    /**
     * @param null|string $token Competition::$onlineJoinToken - null = the link is off
     */
    public function of(null|string $token, int $joined, null|string $doorNote): OnlineJoinLink
    {
        if ($token === null) {
            return new OnlineJoinLink(url: null, qr: null, joined: 0, doorNote: null);
        }

        $url = $this->urlGenerator->generate('online_join_link', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL);

        return new OnlineJoinLink(url: $url, qr: $this->qrCode->svg($url), joined: $joined, doorNote: $doorNote);
    }
}
