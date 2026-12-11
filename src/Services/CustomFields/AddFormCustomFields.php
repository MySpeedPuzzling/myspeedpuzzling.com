<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CustomFields;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\CustomFieldsForm;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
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
        private CustomValuesOfAddedResult $customValuesOfAddedResult,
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

        foreach ($this->customValuesOfAddedResult->save($playerId, $solvingTimeId, $submitted) as $warning) {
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
