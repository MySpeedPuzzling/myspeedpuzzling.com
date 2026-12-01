<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistClaim;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\ArtistClaimNotFound;
use SpeedPuzzling\Web\Value\ArtistClaimStatus;

readonly final class ArtistClaimRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws ArtistClaimNotFound
     */
    public function get(string $claimId): ArtistClaim
    {
        if (Uuid::isValid($claimId) === false) {
            throw new ArtistClaimNotFound();
        }

        return $this->entityManager->find(ArtistClaim::class, Uuid::fromString($claimId)) ?? throw new ArtistClaimNotFound();
    }

    public function exists(string $claimId): bool
    {
        return Uuid::isValid($claimId) && $this->entityManager->find(ArtistClaim::class, Uuid::fromString($claimId)) !== null;
    }

    /**
     * The player's claims and requests still waiting for an admin - at most ArtistClaim::MAX_PENDING_PER_PLAYER.
     *
     * @return list<ArtistClaim>
     */
    public function pendingOf(Player $player): array
    {
        return $this->entityManager->getRepository(ArtistClaim::class)->findBy([
            'player' => $player,
            'status' => ArtistClaimStatus::Pending,
        ]);
    }

    /**
     * Every claim of the artist, decided ones too - a merge points them at the survivor.
     *
     * @return list<ArtistClaim>
     */
    public function ofArtist(Artist $artist): array
    {
        return $this->entityManager->getRepository(ArtistClaim::class)->findBy(['artist' => $artist]);
    }

    public function save(ArtistClaim $claim): void
    {
        $this->entityManager->persist($claim);
    }
}
