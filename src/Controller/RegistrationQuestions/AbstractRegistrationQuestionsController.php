<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\RegistrationQuestions;

use SpeedPuzzling\Web\Controller\CustomFields\CustomFieldsController;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidRegistrationQuestion;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Value\RegistrationQuestionProblem;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The organiser's pages for their own questions (docs/features/competitions-management/registration.md "Own questions"): all of
 * them belong to an event the viewer may edit, and lead back to the list in its registration settings.
 */
abstract class AbstractRegistrationQuestionsController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'registration-questions';
    public const string LIST_ANCHOR = 'registration-own-questions';

    protected const string PATH = '/{_locale}/manage-event-registration/{competitionId}/questions';
    protected const array OF_AN_EVENT = ['_locale' => CustomFieldsController::LOCALES, 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT];
    protected const array OF_A_QUESTION = [...self::OF_AN_EVENT, 'questionId' => FirstTryConflictsController::ID_REQUIREMENT];

    protected GetCompetitionEvents $getCompetitionEvents;
    protected MessageBusInterface $messageBus;
    protected TranslatorInterface $translator;

    #[Required]
    public function setServices(GetCompetitionEvents $getCompetitionEvents, MessageBusInterface $messageBus, TranslatorInterface $translator): void
    {
        $this->getCompetitionEvents = $getCompetitionEvents;
        $this->messageBus = $messageBus;
        $this->translator = $translator;
    }

    /**
     * Loaded before the access check: a missing event (a deleted draft) is 404, not 403
     *
     * @throws CompetitionNotFound
     */
    protected function event(string $competitionId): CompetitionEvent
    {
        $event = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $event->id);

        return $event;
    }

    protected function checkToken(Request $request): void
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }
    }

    /**
     * @return list<RegistrationQuestionProblem> why the bus refused it, none = done
     */
    protected function problemsOf(object $message): array
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (InvalidRegistrationQuestion $refused) {
            return $refused->problems;
        }

        return [];
    }

    protected function backToTheList(string $competitionId): RedirectResponse
    {
        return $this->redirectToRoute('manage_competition_registration', ['competitionId' => $competitionId, '_fragment' => self::LIST_ANCHOR], Response::HTTP_SEE_OTHER);
    }
}
