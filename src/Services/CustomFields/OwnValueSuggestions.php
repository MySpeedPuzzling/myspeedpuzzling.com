<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CustomFields;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetCollectionItemCustomValues;
use SpeedPuzzling\Web\Results\CustomFieldOverview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CustomFieldType;
use SpeedPuzzling\Web\Value\StandardCustomField;

/**
 * The owner's own earlier texts as suggestions for the text fields of their collection puzzles
 * (docs/features/collections/home-collection/README.md "Owner tools") - a `<datalist>` in the owner's own forms: "Your
 * copy" and the bulk "Set a field…".
 *
 * Which fields: decided by the field, never by what it holds today - the ready-made "Where it is" and "Bought from"
 * are one line by nature (a shelf, a shop) and get a one-line input with the suggestions; every other text field
 * (Private notes, the player's own text fields) stays a textarea - a note-like field must never lose its lines.
 *
 * **Whose: the signed-in player's, resolved here** - no player id to pass. One statement, only when such a field is
 * among the given ones; reading never fails the form (no suggestions then).
 */
readonly final class OwnValueSuggestions
{
    public const int PER_FIELD = 30;

    private const array ONE_LINE = [StandardCustomField::WhereItIs, StandardCustomField::BoughtFrom];

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetCollectionItemCustomValues $getCollectionItemCustomValues,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<CustomFieldOverview> $fields the signed-in player's fields the form shows
     * @return array<string, list<string>> keyed by field id - every one-line field of the given ones, with its
     *                                     suggestions (possibly none)
     */
    public function forCollectionItemFieldsOfSignedInViewer(array $fields): array
    {
        $oneLine = [];

        foreach ($fields as $field) {
            if ($field->type === CustomFieldType::Text && in_array($field->standard, self::ONE_LINE, true)) {
                $oneLine[$field->fieldId] = [];
            }
        }

        if ($oneLine === []) {
            return [];
        }

        try {
            $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

            if ($viewerId === null) {
                return [];
            }

            $texts = $this->getCollectionItemCustomValues->textsOfViewer(array_keys($oneLine), $viewerId, self::PER_FIELD);

            foreach (array_keys($oneLine) as $fieldId) {
                // A text of several lines is no suggestion for one line
                $oneLine[$fieldId] = array_values(array_filter(
                    $texts[$fieldId] ?? [],
                    static fn (string $text): bool => !str_contains($text, "\n") && !str_contains($text, "\r"),
                ));
            }

            return $oneLine;
        } catch (\Throwable $exception) {
            // The statement's parameters are ids - nothing of a value is in it
            $this->logger->warning('Suggestions of own field values could not be loaded - the form is shown without them', [
                'exception' => $exception,
            ]);

            return $oneLine;
        }
    }
}
