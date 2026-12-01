<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Repository\ArtistClaimRepository;
use SpeedPuzzling\Web\Repository\ArtistMaintainerRepository;

/**
 * ArtistMerger's part for the artist pages' people (docs/features/artists/README.md "P6"): the duplicate's maintainers
 * look after the survivor (one already maintaining it keeps the survivor's row, the duplicate's goes), and every claim
 * of the duplicate - waiting or decided - is about the survivor. Moved as objects before the duplicate is deleted:
 * its foreign keys cascade, so whatever stayed would be gone with it.
 *
 * A player waiting on both artists then has two pending claims of the survivor; the admin decides both (approving a
 * second one adds nobody twice).
 */
readonly final class ArtistPageTeamMerger
{
    public function __construct(
        private ArtistMaintainerRepository $artistMaintainerRepository,
        private ArtistClaimRepository $artistClaimRepository,
    ) {
    }

    public function merge(Artist $duplicate, Artist $into): void
    {
        foreach ($this->artistMaintainerRepository->ofArtist($duplicate) as $maintainer) {
            if ($this->artistMaintainerRepository->find($into, $maintainer->player) !== null) {
                $this->artistMaintainerRepository->delete($maintainer);

                continue;
            }

            $maintainer->artistMergedInto($into);
        }

        foreach ($this->artistClaimRepository->ofArtist($duplicate) as $claim) {
            $claim->artistMergedInto($into);
        }
    }
}
