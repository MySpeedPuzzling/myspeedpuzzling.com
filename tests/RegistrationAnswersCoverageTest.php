<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * What people answer to an organiser's own questions - names of others among it - is seen by the person and the event's
 * organisers only, and deleted 60 days after the event (docs/features/competitions-management/registration.md "Own questions").
 * Never a public page, an API, somebody else's e-mail, the search, a log. Every file that touches an answer is listed with its
 * reason: a new one fails here until somebody decided that it keeps the promise.
 */
final class RegistrationAnswersCoverageTest extends TestCase
{
    private const array ALLOWED = [
        'src/Entity/CompetitionRegistrationAnswer.php' => 'the answer itself',
        'src/Entity/CompetitionRegistrationNamedPuzzler.php' => 'somebody named in it',
        'src/Repository/CompetitionRegistrationNamedPuzzlerRepository.php' => 'the names of one account in the answers of one other, to take the account off them',
        'src/Repository/NotificationRepository.php' => 'whether a name still stands: an unread "named you as a teammate" goes with it',
        'src/Query/GetNamedTeammates.php' => 'tells whoever is named by whom, as far as they may know it: nothing else of the answer',
        'src/Entity/CompetitionParticipant.php' => 'the person\'s answers: given, taken back, taken along, forgotten',
        'src/Entity/GuestRegistration.php' => 'wait there for the confirmation',
        'src/Value/RegistrationAnswers.php' => 'what a form sent',
        'src/Value/RegistrationOwnAnswer.php' => 'one answer on its way',
        'src/Value/RegistrationOwnAnswers.php' => 'all of a person on their way',
        'src/Value/RegistrationOwnAnswersRead.php' => 'the same, checked',
        'src/Value/RegistrationQuestion.php' => 'the rules of an answer',
        'src/Message/ChangeRegistrationAnswers.php' => 'the person changes them',
        'src/MessageHandler/ChangeRegistrationAnswersHandler.php' => 'the person changes them',
        'src/MessageHandler/JoinCompetitionHandler.php' => 'a registration with an account',
        'src/MessageHandler/ChooseRegistrationRoundsHandler.php' => 'a registration to rounds',
        'src/MessageHandler/RequestGuestRegistrationHandler.php' => 'a registration without an account',
        'src/MessageHandler/ConfirmGuestRegistrationHandler.php' => 'its confirmation',
        'src/Services/RegistrationOwnQuestions.php' => 'reads what was sent, and the person\'s own change',
        'src/Repository/CompetitionRegistrationQuestionRepository.php' => 'which options somebody chose, without whom',
        'src/Services/ParticipantImport/ParticipantImportApplier.php' => 'the person goes on with another row, and what the organiser corrected',
        'src/Services/ParticipantsSheet/Undo/ApprovalUndo.php' => 'an approval taken back: which questions the row that ended had answered goes into the receipt, never an answer; they go back to that row',
        'src/MessageHandler/EraseParticipantEmailsHandler.php' => 'deletes them 60 days after the event',
        'src/Query/GetEventsWithParticipantEmails.php' => 'which events have any to delete',
        'src/Query/GetPlacesOfName.php' => 'where a name to be deleted for good is stored, somebody named in an answer among them: for an admin, nothing else of the answer',
        'src/Query/GetRegistrationPhones.php' => 'whose are to be deleted at an event that lost its date',
        'src/Services/ParticipantLinking/ParticipantLinksOfDeletedAccount.php' => 'deletes them with the account',
        'src/Services/Sentry/GenericObjectSerializer.php' => 'withholds them from Sentry',
        'src/Controller/JoinCompetitionController.php' => 'the person\'s own form, with an account',
        'src/Controller/ChooseRegistrationRoundsController.php' => 'the person\'s own form, with rounds',
        'src/Controller/GuestRegistrationController.php' => 'the person\'s own form, without an account',
        'src/Controller/GuestRegistrationLinkController.php' => 'behind the personal link',
        'src/Controller/MyRegistrationController.php' => 'the person\'s own page',
        'src/Message/ChangeGuestRegistration.php' => 'with a round they add',
        'src/MessageHandler/ChangeGuestRegistrationHandler.php' => 'with a round they add',
        'src/Message/ChangeGuestRegistrationAnswers.php' => 'the person changes them',
        'src/MessageHandler/ChangeGuestRegistrationAnswersHandler.php' => 'the person changes them',
        'src/Query/GetGuestRegistration.php' => 'the waiting ones, by the personal link, for the form it opens again',
        'src/Results/GuestRegistrationView.php' => 'the waiting ones, for that form',
        'src/Query/GetRegistrationQuestions.php' => 'one participant\'s own ones, for their own forms and page',
        'src/Results/PersonsRegistrationQuestions.php' => 'one participant\'s own ones',
        'src/Results/OwnRegistrationAnswers.php' => 'the answers on "Your registration" and on the personal link',
        'src/Results/RegistrationQuestionForm.php' => 'what a form shows again',
        'src/Results/RegistrationQuestionField.php' => 'what a field shows again',
        'src/Controller/ManageCompetitionRegistrationController.php' => 'the organisers\' settings: how many people said what, nobody by name',
        'src/Controller/RegistrationQuestions/PreviewRegistrationQuestionsController.php' => 'the form without any answer',
        'src/Controller/RegistrationQuestions/EditRegistrationQuestionController.php' => 'the same, for one question',
        'src/Controller/RegistrationQuestions/EditPairOrTeamQuestionController.php' => 'the organisers\' page: how many people answered, nobody by name',
        // Somebody who registers a whole pair or team (registration.md): only of people whose place nobody took yet
        'src/Message/AnswerForTeammate.php' => 'the captain answers for somebody they wrote down',
        'src/MessageHandler/AnswerForTeammateHandler.php' => 'the same, refused once the place is taken',
        'src/Services/WholeTeamWindow.php' => 'the window for that, and the names of the team as they were sent',
        'src/Services/WholeTeams.php' => 'the names of the team as they were sent, never an answer',
        'src/Results/WholeTeamForm.php' => 'the same, what the form shows again',
        'src/Results/WholeTeamField.php' => 'the same, for one round',
        // Which answers were changed, and when: never what they say
        'src/Entity/CompetitionRegistrationChange.php' => 'that the person changed an answer, for the organisers',
        'src/Entity/CompetitionRegistrationLook.php' => 'when an organiser last looked at the changed ones',
        'src/Repository/CompetitionRegistrationLookRepository.php' => 'the same',
        'src/Message/LookAtChangedRegistrationAnswers.php' => 'the same',
        'src/MessageHandler/LookAtChangedRegistrationAnswersHandler.php' => 'the same',
        'src/Query/GetChangedRegistrationAnswers.php' => 'the organisers\' sheet: which were changed since this organiser looked',
        'src/Results/ParticipantsSheet/ParticipantsSheetChangedAnswer.php' => 'the organisers\' sheet: one of them',
        'src/Results/ParticipantsSheet/ParticipantsSheetAnswerReminders.php' => 'the organisers\' sheet: which questions are open, never an answer',
        'src/Results/ParticipantsSheet/ParticipantsSheetChangedAnswers.php' => 'the organisers\' sheet: all of them',
        'src/Results/ParticipantsSheet/ParticipantsSheetState.php' => 'the organisers\' sheet carries them',
        'src/Controller/ParticipantsSheet/ParticipantsSheetChangedAnswersController.php' => 'the organisers\' sheet: they have looked',
        'src/Controller/ParticipantsSheet/ParticipantsSheetController.php' => 'the address of that, for the organisers\' sheet',
        'assets/participants_sheet/changed_answers.js' => 'the organisers\' sheet: the button and the window with them',
        'assets/participants_sheet/sheet_model.js' => 'the organisers\' sheet holds what the state brought',
        'assets/participants_sheet/views/people_view.js' => 'the organisers\' sheet: the button above the people',
        'assets/participants_sheet/views/people_list_view.js' => 'the same on a phone',
        // Who still owes an answer (registration.md "Asking by e-mail"): never what somebody said
        'src/Services/AnswerReminders.php' => 'whose answers are missing, for the organisers\' e-mail to them',
        'src/Services/ParticipantsSheet/SheetAnswerReminders.php' => 'the same for the organisers\' sheet',
        'src/Services/RegistrationAnswersForOrganisers.php' => 'for the organisers\' sheet and its export',
        'src/Results/RegistrationAnswersOfEvent.php' => 'the same, by person',
        'src/Results/RegistrationQuestionCounts.php' => 'the organisers\' settings: how many people said what, nobody by name',
        'src/Results/ParticipantsSheet/ParticipantsSheetAnswer.php' => 'the organisers\' sheet',
        'src/Query/GetParticipantsSheetState.php' => 'the organisers\' sheet',
        'src/Query/GetParticipantsSheetVersion.php' => 'the organisers\' sheet: a hash of it',
        'src/Services/CompetitionParticipantExporter.php' => 'the organisers\' export',
        'src/Value/SheetAnswerValue.php' => 'one answer as the organiser corrects it in their sheet',
        'src/Services/ParticipantsSheet/SheetChangesPlanner.php' => 'the organiser corrects them in their sheet',
        'src/Services/ParticipantsSheet/Plan/SheetPlanRun.php' => 'the organiser corrects them in their sheet',
        'src/Services/ParticipantImport/Plan/ParticipantImportOperations.php' => 'the corrected ones on their way',
        'src/Value/RegistrationAnswerState.php' => 'whether there is one',
        'src/Value/GuestRegistrationForm.php' => 'what the form without an account sent',
        'src/Services/GuestRegistrationChecks.php' => 'checks them before anything is sent',
        'src/Services/GuestRegistrationMemo.php' => 'the form as it was, for the page after it, until the link dies',
        'src/Services/DeletedNames/StoredNames.php' => 'deletes the name of somebody named in an answer, on their request',
    ];

    private const string TOUCHES = '/competition_registration_change|CompetitionRegistrationChange\b|CompetitionRegistrationLook|(?<!takes)Changed(?:Registration)?Answer|RegistrationAnswers(?:ForOrganisers|OfEvent)|ParticipantsSheetAnswer|->answersAt\(|competition_registration_answer|competition_registration_named_puzzler|\bown_answers\b|CompetitionRegistrationAnswer\b|CompetitionRegistrationNamedPuzzler\b|own(?:Registration)?Answers?(?:Of|To)?\b/i';

    public function testOnlyTheListedFilesTouchAnAnswer(): void
    {
        $root = dirname(__DIR__);
        $found = [];

        foreach (['src', 'templates', 'assets'] as $directory) {
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory)) as $file) {
                if ($file->isFile() === false || in_array($file->getExtension(), ['php', 'twig', 'js'], true) === false) {
                    continue;
                }

                $code = (string) preg_replace(['~^\s*(?:\*|//|/\*\*).*$~m', '~\{#.*?#\}~s'], '', (string) file_get_contents($file->getPathname()));

                if (preg_match(self::TOUCHES, $code) === 1) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        sort($found);
        $allowed = array_keys(self::ALLOWED);
        sort($allowed);

        self::assertSame($allowed, $found, 'A new reader of people\'s answers - make sure only they and the organisers see them, and that they go after 60 days, then list it here with the reason');
    }
}
