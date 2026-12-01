<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ArtistClaim;
use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\Message\RequestArtistPage;
use SpeedPuzzling\Web\Repository\ArtistClaimRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\ArtistClaimInput;
use SpeedPuzzling\Web\Value\ArtistName;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Request your artist page" (docs/features/artists/README.md "P6"): a pending request with the proposed name - no
 * artist is made until an admin approves it (then through ArtistResolver: an artist of the same folded name by then is
 * that artist). Refused for a name the player already waits on, and above ArtistClaim::MAX_PENDING_PER_PLAYER
 * waiting claims and requests. A resend of the same id is answered as saved.
 */
#[AsMessageHandler]
readonly final class RequestArtistPageHandler
{
    public function __construct(
        private ArtistClaimRepository $artistClaimRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ArtistClaimRefused
     */
    public function __invoke(RequestArtistPage $message): void
    {
        if ($this->artistClaimRepository->exists($message->claimId)) {
            return;
        }

        $player = $this->playerRepository->get($message->playerId);
        $name = ArtistClaimInput::proposedName($message->proposedName);
        $note = ArtistClaimInput::note($message->note);
        $proofUrl = ArtistClaimInput::proofUrl($message->proofUrl);
        $key = ArtistName::key($name);

        $pending = $this->artistClaimRepository->pendingOf($player);

        foreach ($pending as $claim) {
            $claimedName = $claim->artist !== null ? $claim->artist->name : $claim->proposedName;

            if ($claimedName !== null && ArtistName::key($claimedName) === $key) {
                throw new ArtistClaimRefused(ArtistClaimRefused::ALREADY_PENDING);
            }
        }

        if (count($pending) >= ArtistClaim::MAX_PENDING_PER_PLAYER) {
            throw new ArtistClaimRefused(ArtistClaimRefused::TOO_MANY_PENDING);
        }

        $this->artistClaimRepository->save(new ArtistClaim(
            id: Uuid::fromString($message->claimId),
            player: $player,
            artist: null,
            proposedName: $name,
            note: $note,
            proofUrl: $proofUrl,
            createdAt: $this->clock->now(),
        ));
    }
}
