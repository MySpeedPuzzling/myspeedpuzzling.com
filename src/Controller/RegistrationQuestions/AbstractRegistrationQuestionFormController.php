<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\FormData\PairOrTeamQuestionFormData;
use SpeedPuzzling\Web\FormData\RegistrationQuestionFormData;
use SpeedPuzzling\Web\FormType\RegistrationQuestionFormType;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Writing a question, a new one or one that is there
 */
abstract class AbstractRegistrationQuestionFormController extends AbstractRegistrationQuestionsController
{
    private GetRegistrationRounds $getRegistrationRounds;
    private RoundNames $roundNames;

    #[Required]
    public function setRoundServices(GetRegistrationRounds $getRegistrationRounds, RoundNames $roundNames): void
    {
        $this->getRegistrationRounds = $getRegistrationRounds;
        $this->roundNames = $roundNames;
    }

    /**
     * @return FormInterface<RegistrationQuestionFormData>
     */
    protected function form(CompetitionEvent $event, RegistrationQuestionFormData $data, bool $isNew): FormInterface
    {
        // Nobody chooses a round here: everybody is asked - a question that is about some rounds already still says so
        $rounds = $event->registrationByRound || $data->onlyChosenRounds ? $this->getRegistrationRounds->ofCompetition($event->id) : [];

        // With one round everybody is in it: nothing to choose
        if (count($rounds) === 1 && $data->onlyChosenRounds === false) {
            $rounds = [];
        }

        return $this->createForm(RegistrationQuestionFormType::class, $data, [
            'is_new' => $isNew,
            'is_ready_made' => $data->preset !== null,
            'kind' => $isNew && $data->preset === null ? null : $data->kind,
            'rounds' => array_map(fn (RegistrationRound $round): string => $this->roundNames->shown($round->name, $round->generatedName), $rounds),
        ]);
    }

    /**
     * Each beside the field it is about
     *
     * @param FormInterface<RegistrationQuestionFormData>|FormInterface<PairOrTeamQuestionFormData> $form
     * @param list<RegistrationQuestionProblem> $problems
     */
    protected function say(FormInterface $form, array $problems): void
    {
        foreach ($problems as $problem) {
            $field = match ($problem) {
                RegistrationQuestionProblem::LabelMissing, RegistrationQuestionProblem::LabelTooLong, RegistrationQuestionProblem::TextInvalid => 'label',
                RegistrationQuestionProblem::HelpTooLong => 'help',
                RegistrationQuestionProblem::NoRound, RegistrationQuestionProblem::WrongRound, RegistrationQuestionProblem::RoundAskedAlready => 'roundIds',
                RegistrationQuestionProblem::AsksNothing => 'asksPeople',
                RegistrationQuestionProblem::PeopleOutOfRange => 'maxPeople',
                RegistrationQuestionProblem::TooFewOptions, RegistrationQuestionProblem::TooManyOptions, RegistrationQuestionProblem::OptionTooLong,
                RegistrationQuestionProblem::OptionTwice => 'options',
                RegistrationQuestionProblem::NumberLimitOutOfRange => 'maxNumber',
                // A renamed option is asked about in its own line, the form says so on top
                default => null,
            };
            $error = new FormError($this->translator->trans('registration_question.problem.' . $problem->value, ['%limit%' => match ($problem) {
                RegistrationQuestionProblem::LabelTooLong => RegistrationQuestion::LABEL_MAX_LENGTH,
                RegistrationQuestionProblem::HelpTooLong => RegistrationQuestion::HELP_MAX_LENGTH,
                RegistrationQuestionProblem::TooFewOptions => RegistrationQuestion::MIN_OPTIONS,
                RegistrationQuestionProblem::TooManyOptions => RegistrationQuestion::MAX_OPTIONS,
                RegistrationQuestionProblem::OptionTooLong => RegistrationQuestion::OPTION_MAX_LENGTH,
                RegistrationQuestionProblem::NumberLimitOutOfRange => RegistrationQuestion::NUMBER_MAX,
                RegistrationQuestionProblem::PeopleOutOfRange => RegistrationQuestion::MAX_PEOPLE,
                RegistrationQuestionProblem::TooManyKept => RegistrationQuestion::MAX_KEPT,
                default => RegistrationQuestion::MAX_IN_USE,
            }]));
            ($field !== null && $form->has($field) ? $form->get($field) : $form)->addError($error);
        }
    }
}
