<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;
use SpeedPuzzling\Web\Value\LockScreenSwitch;
use SpeedPuzzling\Web\Value\PushCategory;

/**
 * The player's push switches, one per PushCategory (docs/features/mobile-apps/push-notifications.md). No row = every
 * category at its default; a row is written the first time the player saves the Push notifications page. Separate from
 * the e-mail switches on purpose. The lock screen's switches stand beside them (LockScreenSwitch).
 */
#[Entity]
class PushSettings
{
    /**
     * @param array<string, bool> $categories PushCategory value => on; a category missing here is at its default
     */
    public function __construct(
        #[Id]
        #[OneToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public Player $player,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true])]
        public array $categories = [],
        /** @var array<string, bool> LockScreenSwitch value => on; one missing here is at its default */
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '{}'])]
        public array $lockScreen = [],
    ) {
    }

    public function isEnabled(PushCategory $category): bool
    {
        return $category->isOnIn($this->categories);
    }

    /**
     * Only what was changed: a kind missing here stays as it is - a page may show only some of them, and one nobody
     * touched is not stored as if it had been chosen (switchOnUnlessTurnedOff() would then never switch it on)
     *
     * @param array<string, bool> $categories
     */
    public function change(array $categories): void
    {
        // "Results added with you" asks "Puzzling together" only as long as nobody touched either (PushCategory::isOnIn()): a tap on
        // that one leaves this one as it stands on the page
        if (array_key_exists(PushCategory::Together->value, $categories) && !array_key_exists(PushCategory::AddedWithYou->value, $this->categories)) {
            $this->categories[PushCategory::AddedWithYou->value] = $this->isEnabled(PushCategory::AddedWithYou);
        }

        foreach (PushCategory::cases() as $category) {
            if (array_key_exists($category->value, $categories)) {
                $this->categories[$category->value] = $categories[$category->value];
            }
        }
    }

    /**
     * Only what was changed, as above
     *
     * @param array<string, bool> $switches
     */
    public function changeLockScreen(array $switches): void
    {
        foreach (LockScreenSwitch::cases() as $switch) {
            if (array_key_exists($switch->value, $switches)) {
                $this->lockScreen[$switch->value] = $switches[$switch->value];
            }
        }
    }

    /**
     * One switch on, the others as they are - the soft ask after a saved time: the player said yes to "we'll tell you
     * when a puzzler you follow adds a time" (push/_soft_ask.html.twig). A switch the player turned off (stored false)
     * stays off: the sheet never overrides their own choice.
     */
    public function switchOnUnlessTurnedOff(PushCategory $category): void
    {
        if (($this->categories[$category->value] ?? null) === false) {
            return;
        }

        $this->change([$category->value => true]);
    }
}
