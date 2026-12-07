<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;

/**
 * What a result shows of its photos to other people (docs/features/result-photos.md §2): one row per result whose
 * player decided - the "Show to others" switch of the add/edit form, or "Show all older photos" in Edit profile. The
 * switch covers every photo of the result (the cover and photos 2-5).
 *
 * **No row means private**: every photo uploaded before phase 2 has none and stays seen only by whoever may edit the
 * result. The player's own default ("Show new photos to others", `player.show_new_result_photos`) only pre-sets the
 * switch in the form; it is never read when a page shows photos, so changing it publishes nothing. An explicit "off"
 * is a row too - the bulk "Show all older photos" leaves it off.
 *
 * Whoever may see the result unmasked sees public photos (ResultPhotosVisibility) - a block, a private player the
 * viewer is not allowed to see, a hidden puzzle or an imported result still hide them. Goes with the result (the
 * foreign key cascades). The video columns of phase 4 come to this table later.
 */
#[Entity]
class ResultMedia
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[OneToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PuzzleSolvingTime $puzzleSolvingTime,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::BOOLEAN)]
        public bool $photosPublic,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * The player switched "Show to others" for this result (the add/edit form). Unchanged when it already is so.
     */
    public function showPhotosToOthers(bool $public, DateTimeImmutable $now): void
    {
        if ($this->photosPublic === $public) {
            return;
        }

        $this->photosPublic = $public;
        $this->updatedAt = $now;
    }

    /**
     * The result went to another member when its player deleted their account (DeletePlayerHandler): the switch was
     * the deleted player's choice - the new owner decides again, the photos are private until then.
     */
    public function hideAfterOwnershipTransfer(DateTimeImmutable $now): void
    {
        $this->showPhotosToOthers(false, $now);
    }
}
