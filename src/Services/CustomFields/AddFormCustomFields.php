<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CustomFields;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\InvalidCustomValue;
use SpeedPuzzling\Web\Message\SetSolvingTimeCustomValues;
use SpeedPuzzling\Web\Query\GetCustomFields;
use SpeedPuzzling\Web\Results\CustomFieldsForm;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CustomValues;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The player's own fields in the add-result form (docs/features/custom-fields.md "The add form"). The form is the
 * most important one of the app, so everything here is beside it and nothing here can stop it:
 *
 * - the fields are plain inputs next to the Symfony form, never its children - no value typed into one can make the
 *   form invalid, and a form rendered without them is the form as it always was;
 * - loading the fields fails open: any error = the form of a player without custom fields (a warning is logged);
 * - the values are saved after the result is saved, as a step of their own that never throws: a value that can not
 *   be stored is left out and the player is told which field, any other failure is logged and the player is told
 *   the result is saved and where to fill the fields in;
 * - the kill switch `CUSTOM_FIELDS_IN_ADD_FORM` (docs/features/feature_flags.md) turns both off.
 *
 * Whose fields: always the signed-in player's - resolved here, never handed in, so no caller can ask for anybody
 * else's.
 */
readonly final class AddFormCustomFields
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private ViewerResultFields $viewerResultFields,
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
     * The "My fields" block of the signed-in player's form, with what a refused submit held - null for a player
     * without fields for results, while the switch is off, and whenever anything goes wrong.
     */
    public function forForm(Request $request): null|CustomFieldsForm
    {
        if ($this->enabled === false) {
            return null;
        }

        try {
            $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

            if ($playerId === null) {
                return null;
            }

            $fields = $this->viewerResultFields->of($request, $playerId);

            if ($fields === []) {
                return null;
            }

            return new CustomFieldsForm($fields, $request->isMethod('POST') ? SubmittedCustomValues::of($request) : []);
        } catch (\Throwable $exception) {
            // Reading the fields carries no value of anybody - the exception goes to the log as it is
            $this->logger->warning('Custom fields could not be loaded for the add form - the form is shown without them', [
                'exception' => $exception,
            ]);

            return null;
        }
    }

    /**
     * After the signed-in player's result is saved - also when the form was sent again and answered with the saved
     * result (the write stores the same twice). Never throws, and never leaves Doctrine in a state the caller would
     * have to know about: the caller builds its answer before this and only returns it after.
     */
    public function saveSubmitted(Request $request, string $solvingTimeId): void
    {
        if ($this->enabled === false) {
            return;
        }

        try {
            $submitted = SubmittedCustomValues::of($request);

            if (array_filter($submitted, static fn (string $value): bool => trim($value) !== '') === []) {
                return;
            }

            $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        } catch (\Throwable $exception) {
            $this->tellNotSaved($request, $solvingTimeId, $exception);

            return;
        }

        if ($playerId === null) {
            return;
        }

        foreach ($this->saveValues($playerId, $solvingTimeId, $submitted) as $warning) {
            $this->flash($request, $warning);
        }
    }

    /**
     * What the player typed into their fields, kept to be saved later (a hidden result's release) - nothing while the
     * switch is off.
     *
     * @return array<string, string>
     */
    public function submittedForLater(Request $request): array
    {
        if ($this->enabled === false) {
            return [];
        }

        return array_filter(SubmittedCustomValues::of($request), static fn (string $value): bool => trim($value) !== '');
    }

    /**
     * The values the form would send (`my_fields[<id>]`, SubmittedCustomValues::of()), saved for $playerId - the
     * caller vouches it is the player who added the result. A hidden result's release saves the values kept with it
     * through here (docs/features/hidden-results.md §5). Never throws.
     *
     * @param array<string, string> $submitted keyed by (lower case) field id, as typed
     * @return list<string> what the player must be told (translated)
     */
    public function saveValues(string $playerId, string $solvingTimeId, array $submitted): array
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

    private function tellNotSaved(Request $request, string $solvingTimeId, \Throwable $exception): void
    {
        foreach ($this->notSaved($solvingTimeId, $exception) as $warning) {
            $this->flash($request, $warning);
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

    private function flash(Request $request, string $message): void
    {
        if ($request->hasSession() === false) {
            return;
        }

        $session = $request->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $message);
        }
    }
}
