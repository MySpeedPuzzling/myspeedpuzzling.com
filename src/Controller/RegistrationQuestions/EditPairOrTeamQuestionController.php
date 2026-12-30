<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Exceptions\RegistrationQuestionNotFound;
use SpeedPuzzling\Web\FormData\PairOrTeamQuestionFormData;
use SpeedPuzzling\Web\FormType\PairOrTeamQuestionFormType;
use SpeedPuzzling\Web\Message\EditRegistrationQuestion;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Services\RegistrationAnswersForOrganisers;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * What a "Pair or team" question asks. Its round stays: another round is another question
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EditPairOrTeamQuestionController extends AbstractRegistrationQuestionFormController
{
    #[Route(path: self::PATH . '/{questionId}/pair-or-team', name: 'edit_pair_or_team_question', requirements: self::OF_A_QUESTION, methods: ['GET', 'POST'])]
    public function __invoke(
        Request $request,
        string $competitionId,
        string $questionId,
        GetRegistrationQuestions $getRegistrationQuestions,
        RegistrationAnswersForOrganisers $answersForOrganisers,
    ): Response {
        $event = $this->event($competitionId);
        $asked = $getRegistrationQuestions->ofCompetition($event->id)[strtolower($questionId)] ?? throw new RegistrationQuestionNotFound();

        if ($asked->question->kind !== RegistrationQuestionKind::PairOrTeam) {
            throw new RegistrationQuestionNotFound();
        }

        $data = PairOrTeamQuestionFormData::fromQuestion($asked->question);
        $form = $this->createForm(PairOrTeamQuestionFormType::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $problems = $this->problemsOf(new EditRegistrationQuestion($event->id, $asked->question->id, $data->draft()));

            if ($problems === []) {
                $this->addFlash('success', $this->translator->trans('registration_question.flash.saved'));

                return $this->backToTheList($event->id);
            }

            $this->say($form, $problems);
        }

        return $this->render('registration_questions/pair_or_team.html.twig', [
            'competition' => $event,
            'form' => $form,
            'rounds' => $asked->rounds,
            'question' => $asked,
            'answers' => $answersForOrganisers->countAnswered($event->id)[$asked->question->id] ?? 0,
        ]);
    }
}
