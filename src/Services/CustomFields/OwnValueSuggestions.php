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
 * Which fields: every text field - the ready-made "Where it is", "Bought from" and the player's own text fields - is
 * one line with the suggestions; the note-like ready-made ones ("Private notes", "What to work on") stay a textarea.
 * A stored or typed text with a line break keeps the textarea too (CustomFieldsForm::isOneLine()), so no line is lost.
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

        foreach ($fields as $field) {
            if ($field->type === CustomFieldType::Text && in_array($field->standard, self::NOTES, true) === false) {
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
