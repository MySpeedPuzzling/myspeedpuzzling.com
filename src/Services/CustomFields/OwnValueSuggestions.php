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
 * Which fields: the ready-made short text fields ("Where it is", "Bought from", …) are one line with the suggestions;
 * the note-like ready-made ones ("Private notes", "What to work on") stay a textarea. **A player's own text field is
 * one line only once its earlier texts show it holds short values** - at least one, none of several lines; a new own
 * field, or one used for notes, keeps the textarea it always had. A stored or typed text with a line break keeps the
 * textarea too (CustomFieldsForm::isOneLine()), so no line is lost.
 *
 * **Whose: the signed-in player's, resolved here** - no player id to pass. One statement, only when such a field is
 * among the given ones; reading never fails the form (no suggestions then).
 */
readonly final class OwnValueSuggestions
{
    public const int PER_FIELD = 30;

    private const array NOTES = [StandardCustomField::PrivateNotes, StandardCustomField::WhatToWorkOn];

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
        /** @var array<string, true> $own */
        $own = [];

        foreach ($fields as $field) {
            if ($field->type === CustomFieldType::Text && in_array($field->standard, self::NOTES, true) === false) {
                $oneLine[$field->fieldId] = [];

                if ($field->standard === null) {
                    $own[$field->fieldId] = true;
                }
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
                $earlier = $texts[$fieldId] ?? [];
                $singleLine = array_values(array_filter(
                    $earlier,
                    static fn (string $text): bool => !str_contains($text, "\n") && !str_contains($text, "\r"),
                ));

                // An own field stays the textarea it always was until its texts say it holds short values
                if (isset($own[$fieldId]) && ($earlier === [] || count($singleLine) < count($earlier))) {
                    unset($oneLine[$fieldId]);

                    continue;
                }

                // A text of several lines is no suggestion for one line
                $oneLine[$fieldId] = $singleLine;
            }

            return $oneLine;
        } catch (\Throwable $exception) {
            $oneLine = array_diff_key($oneLine, $own);
            // The statement's parameters are ids - nothing of a value is in it
            $this->logger->warning('Suggestions of own field values could not be loaded - the form is shown without them', [
                'exception' => $exception,
            ]);

            return $oneLine;
        }
    }
}
