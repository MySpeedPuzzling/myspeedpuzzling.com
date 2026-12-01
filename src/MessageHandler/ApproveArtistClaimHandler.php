<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ArtistMaintainer;
use SpeedPuzzling\Web\Exceptions\ArtistClaimNotFound;
use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\Message\ApproveArtistClaim;
use SpeedPuzzling\Web\Repository\ArtistClaimRepository;
use SpeedPuzzling\Web\Repository\ArtistMaintainerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ArtistClaimMailer;
use SpeedPuzzling\Web\Services\ArtistResolver;
use SpeedPuzzling\Web\Value\ArtistChoices;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An admin approves a claim or a request of an artist page (docs/features/artists/README.md "P6"): the claimed artist,
 * or for a request the artist of the proposed name - ArtistResolver finds the one whose folded name it is (it may have
 * been added since) or makes it, public at once - gets the player as a maintainer (once), the claim points at it and
 * the player gets the "approved" e-mail. Admins only, pending claims only.
 */
#[AsMessageHandler]
readonly final class ApproveArtistClaimHandler
{
    public function __construct(
        private ArtistClaimRepository $artistClaimRepository,
        private ArtistMaintainerRepository $artistMaintainerRepository,
        private PlayerRepository $playerRepository,
        private ArtistResolver $artistResolver,
        private ArtistClaimMailer $artistClaimMailer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ArtistClaimNotFound
     * @throws ArtistClaimRefused
     */
    public function __invoke(ApproveArtistClaim $message): void
    {
        $claim = $this->artistClaimRepository->get($message->claimId);
        $admin = $this->playerRepository->get($message->adminPlayerId);

        if ($admin->isAdmin === false) {
            throw new ArtistClaimRefused(ArtistClaimRefused::NOT_ADMIN);
        }

        if ($claim->isPending() === false) {
            throw new ArtistClaimRefused(ArtistClaimRefused::NOT_PENDING);
        }

        $now = $this->clock->now();
        $artist = $claim->artist;

        if ($artist === null) {
            [$artist] = $this->artistResolver->resolve(
                ArtistChoices::fromNames([(string) $claim->proposedName]),
                addedBy: $claim->player,
                now: $now,
            );
        }

        if ($this->artistMaintainerRepository->find($artist, $claim->player) === null) {
            $this->artistMaintainerRepository->save(new ArtistMaintainer(
                id: Uuid::uuid7(),
                artist: $artist,
                player: $claim->player,
                since: $now,
            ));
        }

        $note = trim((string) $message->note);
        $claim->approve($artist, $admin, $now, $note !== '' ? $note : null);

        $this->artistClaimMailer->approved($claim, $artist);
    }
}
