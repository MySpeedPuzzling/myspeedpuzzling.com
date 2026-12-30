<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;

#[Entity]
class Collection
{
    public const string SYSTEM_ID = '__system_collection__';

    // Null = what the type brings (CollectionLook); set through changeLook()
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: CollectionIcon::class)]
    public null|CollectionIcon $icon = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: CollectionColor::class)]
    public null|CollectionColor $color = null;

    /**
     * The owner's place for it in their library, null = never placed (CollectionOrder). Written for all collections of a
     * player at once (CollectionRepository::arrange()).
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::INTEGER, nullable: true)]
    public null|int $position = null;

    /**
     * The organization the collection belongs to (docs/features/collections/organization-collections.md): its puzzles
     * are the club's, not the holder's ($player only holds the row), and its team manages it (CollectionAccess).
     * Set through attachTo() / detach(); deleting an organization with collections is refused (OrganizationNotEmpty).
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true)]
    public null|Organization $organization = null;

    /**
     * An organization's collection only: its puzzles are named on the wishlists of the people who follow the organization
     * (docs/features/collections/organization-collections.md O29). The team chooses it, off for every collection until then.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $shownToFollowers = false;

    /**
     * An organization's collection only: its librarians read and answer the requests to borrow from it, beside the team
     * (docs/features/collections/organization-collections.md O30). The team chooses it, off for every collection until then.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $librariansAnswerRequests = false;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Player $player,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 100)]
        public string $name,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::TEXT, nullable: true)]
        public null|string $description,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, enumType: CollectionVisibility::class)]
        public CollectionVisibility $visibility,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        /**
         * What the collection is for (docs/features/collections/types-and-look.md) - only an `owned` one says that its
         * puzzles are at home (OwnedCollectionItem)
         */
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, enumType: CollectionType::class, options: ['default' => 'owned'])]
        public CollectionType $type = CollectionType::Owned,
    ) {
    }

    public function belongsToOrganization(): bool
    {
        return $this->organization !== null;
    }

    /**
     * Only a collection of the holder's own puzzles becomes the organization's (O1): its puzzles are at hand to lend.
     * It stops being the holder's default collection - the puzzles are not the holder's any more.
     */
    public function attachTo(Organization $organization): void
    {
        if ($this->type !== CollectionType::Owned) {
            throw new \LogicException('Only a collection of "My puzzles" belongs to an organization.');
        }

        $this->organization = $organization;
        $this->player->forgetDefaultCollection($this);
    }

    public function detach(): void
    {
        $this->organization = null;
        $this->shownToFollowers = false;
        $this->librariansAnswerRequests = false;
    }

    public function showToFollowers(bool $shown): void
    {
        if ($shown && $this->organization === null) {
            throw new \LogicException('Only an organization\'s collection is shown to its followers.');
        }

        $this->shownToFollowers = $shown;
    }

    public function letLibrariansAnswerRequests(bool $answer): void
    {
        if ($answer && $this->organization === null) {
            throw new \LogicException('Only an organization\'s collection has librarians who answer requests.');
        }

        $this->librariansAnswerRequests = $answer;
    }

    /**
     * Another team member holds the row now (HandOverOrganizationCollectionHandler moves the items, the chosen people
     * and what the former holder kept on the items). The place in the former holder's library goes with them.
     */
    public function handOverTo(Player $holder): void
    {
        if ($this->organization === null) {
            throw new \LogicException('Only an organization\'s collection is handed over.');
        }

        $this->player = $holder;
        $this->position = null;
    }

    public function isPublic(): bool
    {
        return $this->visibility === CollectionVisibility::Public;
    }

    public function changeName(string $name): void
    {
        $this->name = $name;
    }

    public function changeDescription(null|string $description): void
    {
        $this->description = $description;
    }

    public function changeVisibility(CollectionVisibility $visibility): void
    {
        $this->visibility = $visibility;
    }

    /**
     * Call after changeType(): what equals the type's default is stored as null (CollectionLook::stored())
     */
    public function changeLook(null|CollectionIcon $icon, null|CollectionColor $color): void
    {
        [$this->icon, $this->color] = CollectionLook::stored($this->type, $icon, $color);
    }

    /**
     * Nothing of the items changes - comments, copies, photos and own fields stay and are back when the type is. A
     * collection that stops counting as owned can not stay the player's default: the pickers fall back to the main one.
     */
    public function changeType(CollectionType $type): void
    {
        if ($this->organization !== null && $type !== $this->type) {
            throw new \LogicException('The type of an organization\'s collection stays "My puzzles".');
        }

        $this->type = $type;

        if ($type->countsAsOwned() === false) {
            $this->player->forgetDefaultCollection($this);
        }
    }
}
