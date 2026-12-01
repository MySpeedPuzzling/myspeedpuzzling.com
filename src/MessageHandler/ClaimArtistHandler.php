<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ArtistClaim;
use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Message\ClaimArtist;
use SpeedPuzzling\Web\Query\GetArtistPages;
use SpeedPuzzling\Web\Repository\ArtistClaimRepository;
use SpeedPuzzling\Web\Repository\ArtistMaintainerRepository;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\ArtistClaimInput;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "This is me" (docs/features/artists/README.md "P6"): a pending claim of an existing artist for an admin to decide.
 * Refused for an artist without a public page (one only secret puzzles have), for a maintainer of it already, when
 * the player waits for a decision on the same artist, or already has ArtistClaim::MAX_PENDING_PER_PLAYER claims and
 * requests waiting. A resend of the same claim id is answered as saved.
 */
#[AsMessageHandler]
readonly final class ClaimArtistHandler
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private ArtistClaimRepository $artistClaimRepository,
        private ArtistMaintainerRepository $artistMaintainerRepository,
        private PlayerRepository $playerRepository,
        private GetArtistPages $getArtistPages,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ArtistNotFound
     * @throws ArtistClaimRefused
     */
    public function __invoke(ClaimArtist $message): void
    {
        if ($this->artistClaimRepository->exists($message->claimId)) {
            return;
        }

        $player = $this->playerRepository->get($message->playerId);
        $artist = $this->artistRepository->get($message->artistId);

        // An artist only secret puzzles have has no page - it does not exist for a claim either
        $this->getArtistPages->bySlug($artist->slug);

        $note = ArtistClaimInput::note($message->note);
        $proofUrl = ArtistClaimInput::proofUrl($message->proofUrl);

        if ($this->artistMaintainerRepository->find($artist, $player) !== null) {
            throw new ArtistClaimRefused(ArtistClaimRefused::ALREADY_MAINTAINER);
        }

        $pending = $this->artistClaimRepository->pendingOf($player);

        foreach ($pending as $claim) {
            if ($claim->artist !== null && $claim->artist->id->equals($artist->id)) {
                throw new ArtistClaimRefused(ArtistClaimRefused::ALREADY_PENDING);
            }
        }

        if (count($pending) >= ArtistClaim::MAX_PENDING_PER_PLAYER) {
            throw new ArtistClaimRefused(ArtistClaimRefused::TOO_MANY_PENDING);
        }

        $this->artistClaimRepository->save(new ArtistClaim(
            id: Uuid::fromString($message->claimId),
            player: $player,
            artist: $artist,
            proposedName: null,
            note: $note,
            proofUrl: $proofUrl,
            createdAt: $this->clock->now(),
        ));
    }
}
