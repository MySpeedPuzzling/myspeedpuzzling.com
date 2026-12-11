<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CustomFields;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\InvalidCustomValue;
use SpeedPuzzling\Web\Message\SetSolvingTimeCustomValues;
use SpeedPuzzling\Web\Query\GetCustomFields;
use SpeedPuzzling\Web\Value\CustomValues;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Writes the values a player typed into their own fields onto the result that player just added - the save step of
 * the add form (AddFormCustomFields::saveSubmitted(), the signed-in player) and of a hidden result's release
 * (ReleaseHiddenResultHandler, the row's tracker = the player who added it; docs/features/hidden-results.md §15).
 * The caller vouches for the player: it is never a viewer, never anybody but the one who added the result. Writes
 * only - reads the player's fields to check the values, hands nothing out.
 */
readonly final class CustomValuesOfAddedResult
{
    public function __construct(
        private GetCustomFields $getCustomFields,
        private CustomFieldLabels $customFieldLabels,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire(param: 'customFieldsInAddForm')]
        private bool $enabled,
    ) {
    }

    /**
     * The values the form would send (`my_fields[<id>]`, SubmittedCustomValues::of()), saved for $playerId on the
     * result they just added. Never throws.
     *
     * @param array<string, string> $submitted keyed by (lower case) field id, as typed
     * @return list<string> what the player must be told (translated)
     */
    public function save(string $playerId, string $solvingTimeId, array $submitted): array
    {
        if ($this->enabled === false) {
            return [];
        }

        try {
            $submitted = array_filter($submitted, static fn (string $value): bool => trim($value) !== '');

            if ($submitted === []) {
                return [];
            }

            $fields = [];

            foreach ($this->getCustomFields->usableOnResults($playerId) as $field) {
                $fields[$field->fieldId] = $field;
            }

            $values = [];
            $notSaved = [];
            $unknown = false;

            foreach ($submitted as $fieldId => $value) {
                $field = $fields[strtolower($fieldId)] ?? null;

                // Archived or removed since the form was opened
                if ($field === null) {
                    $unknown = true;

                    continue;
                }

                try {
                    CustomValues::normalise($field->type, $field->choices, $value);
                    $values[$field->fieldId] = $value;
                } catch (InvalidCustomValue) {
                    $notSaved[] = $this->customFieldLabels->label($field);
                }
            }

            if ($values !== []) {
                $this->messageBus->dispatch(new SetSolvingTimeCustomValues($solvingTimeId, $playerId, $values));
            }

            if ($notSaved !== []) {
                return [$this->translator->trans('my_fields.add_form.some_not_saved', [
                    '%fields%' => implode(', ', $notSaved),
                ])];
            }

            if ($unknown) {
                return [$this->translator->trans('my_fields.add_form.not_saved')];
            }

            return [];
        } catch (\Throwable $exception) {
            return $this->notSaved($solvingTimeId, $exception);
        }
    }

    /**
     * @return list<string>
     */
    private function notSaved(string $solvingTimeId, \Throwable $exception): array
    {
        try {
            $this->logger->warning('Custom fields of a saved result could not be saved', [
                'solvingTimeId' => $solvingTimeId,
                // Never the exception itself: a driver's message can quote the values (CustomValuesWriteFailure)
                'exception' => CustomValuesWriteFailure::withoutValues($exception),
            ]);

            return [$this->translator->trans('my_fields.add_form.not_saved')];
        } catch (\Throwable) {
            // The result is saved - nothing about the player's own fields may get in its way
            return [];
        }
    }
}
