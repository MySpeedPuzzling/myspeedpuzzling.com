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
        $this->type = $type;

        if ($type->countsAsOwned() === false) {
            $this->player->forgetDefaultCollection($this);
        }
    }
}
