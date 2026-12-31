<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\ToldWishlistOffer;

readonly final class ToldWishlistOfferRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(ToldWishlistOffer $told): void
    {
        $this->entityManager->persist($told);
    }
}
