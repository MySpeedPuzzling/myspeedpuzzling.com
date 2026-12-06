<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CustomFieldNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidCustomValue;
use SpeedPuzzling\Web\Exceptions\InvalidCustomValues;
use SpeedPuzzling\Web\Message\SetCollectionItemsCustomValue;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\CustomFieldRepository;
use SpeedPuzzling\Web\Value\CustomValueProblem;
use SpeedPuzzling\Web\Value\CustomValues;
use SpeedPuzzling\Web\Value\SetFieldOnSelectedOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Set a field…" on selected collection puzzles (docs/features/collections/home-collection/README.md "Owner tools"):
 * the acting player's own field for collection items, on the acting player's own items of the selected puzzles in one
 * collection. Two statements whatever the size of the selection (the field, the items) - plus the writes.
 *
 * The value is read before any item changes: a refused handler's changes would stay in the entity manager.
 */
#[AsMessageHandler]
readonly final class SetCollectionItemsCustomValueHandler
{
    public function __construct(
        private CustomFieldRepository $customFieldRepository,
        private CollectionItemRepository $collectionItemRepository,
    ) {
    }

    /**
     * @throws CustomFieldNotFound
     * @throws InvalidCustomValues
     */
    public function __invoke(SetCollectionItemsCustomValue $message): SetFieldOnSelectedOutcome
    {
        $field = $this->customFieldRepository->getOwnedByPlayerId($message->fieldId, $message->playerId);
        $fieldId = $field->id->toString();

        // An archived field, one for results only: "no such field", as for the single item's writer
        if ($field->isUsableOnCollectionItems() === false) {
            throw new CustomFieldNotFound();
        }

        try {
            $value = CustomValues::normalise($field->type, $field->choices, $message->value);
        } catch (InvalidCustomValue $refused) {
            throw new InvalidCustomValues([$fieldId => $refused->problem]);
        }

        // Taking a value away from many puzzles at once is not what this does
        if ($value === null) {
            throw new InvalidCustomValues([$fieldId => CustomValueProblem::NotValid]);
        }

        $puzzleIds = array_values(array_unique(array_map('strtolower', $message->puzzleIds)));
        $items = $this->collectionItemRepository->findOfPlayerInCollection($message->playerId, $message->collectionId, $puzzleIds);
        $set = 0;
        $alreadyHadValue = 0;

        foreach ($items as $item) {
            $stored = $item->customValues();

            if ($message->onlyWhereEmpty && $stored->of($fieldId) !== null) {
                $alreadyHadValue++;

                continue;
            }

            $set++;

            if ($stored->of($fieldId) !== $value) {
                $item->changeCustomValues($stored->with([$fieldId => $value]));
            }
        }

        return new SetFieldOnSelectedOutcome(
            set: $set,
            alreadyHadValue: $alreadyHadValue,
            skipped: count($puzzleIds) - count($items),
        );
    }
}
