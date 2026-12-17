<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Results\EventCollection\EventCollectionView;
use SpeedPuzzling\Web\Value\EventCollectionAdders;
use SpeedPuzzling\Web\Value\EventCollectionViewers;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The organiser's switch of an event's collection. Turning it on asks both questions with nothing preselected - also when
 * it is turned on again: only a collection that is on shows its answers (docs/features/collections/event-collections.md).
 */
final class EventCollectionFormData
{
    public bool $enabled = false;
    public null|EventCollectionAdders $whoCanAdd = null;
    public null|EventCollectionViewers $whoCanSee = null;

    public static function of(null|EventCollectionView $collection): self
    {
        $data = new self();

        if ($collection !== null && $collection->enabled) {
            $data->enabled = true;
            $data->whoCanAdd = $collection->whoCanAdd;
            $data->whoCanSee = $collection->whoCanSee;
        }

        return $data;
    }

    #[Assert\Callback]
    public function bothAnsweredWhenOn(ExecutionContextInterface $context): void
    {
        if ($this->enabled === false) {
            return;
        }

        if ($this->whoCanAdd === null) {
            $context->buildViolation('event_collection.who_can_add_required')->atPath('whoCanAdd')->addViolation();
        }

        if ($this->whoCanSee === null) {
            $context->buildViolation('event_collection.who_can_see_required')->atPath('whoCanSee')->addViolation();
        }
    }
}
