<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ArtistClaimNotFound;
use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\Message\RejectArtistClaim;
use SpeedPuzzling\Web\Repository\ArtistClaimRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ArtistClaimMailer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An admin rejects a claim or a request of an artist page (docs/features/artists/README.md "P6") - nothing else
 * changes (a request never made an artist); the player gets the "not approved" e-mail with the admin's words.
 */
#[AsMessageHandler]
readonly final class RejectArtistClaimHandler
{
    public function __construct(
        private ArtistClaimRepository $artistClaimRepository,
        private PlayerRepository $playerRepository,
        private ArtistClaimMailer $artistClaimMailer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ArtistClaimNotFound
     * @throws ArtistClaimRefused
     */
    public function __invoke(RejectArtistClaim $message): void
    {
        $claim = $this->artistClaimRepository->get($message->claimId);
        $admin = $this->playerRepository->get($message->adminPlayerId);

        if ($admin->isAdmin === false) {
            throw new ArtistClaimRefused(ArtistClaimRefused::NOT_ADMIN);
        }

        if ($claim->isPending() === false) {
            throw new ArtistClaimRefused(ArtistClaimRefused::NOT_PENDING);
        }

        $note = trim((string) $message->note);
        $claim->reject($admin, $this->clock->now(), $note !== '' ? $note : null);

        $this->artistClaimMailer->rejected($claim);
    }
}
