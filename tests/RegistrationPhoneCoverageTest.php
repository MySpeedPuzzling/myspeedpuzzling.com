<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A phone number given at a registration is seen by the person and the event's organisers only
 * (docs/features/competitions-management/registration.md "Phone number", privacy policy section 21) - never on a public page,
 * in an API, an e-mail or a log. Every file that reads the column or the property is listed with its reason, so a new reader
 * fails this test until someone decides that it keeps the promise.
 */
final class RegistrationPhoneCoverageTest extends TestCase
{
    private const array ALLOWED = [
        'src/Entity/CompetitionParticipant.php' => 'the column itself',
        'src/Entity/GuestRegistration.php' => 'waits there for the confirmation',
        'src/Value/GuestRegistrationForm.php' => 'the form without an account',
        'src/Value/RegistrationAnswers.php' => 'what a form sent',
        'src/Value/RegistrationQuestions.php' => 'checks what a form sent',
        'src/Services/GuestRegistrationMemo.php' => 'the person\'s own form again, after a mistake',
        'src/Controller/GuestRegistrationLinkController.php' => 'the person\'s own page',
        'src/Query/GetGuestRegistration.php' => 'the person\'s own page, by their link',
        'src/Query/GetRegistrationPhones.php' => 'the person\'s own page, the organisers\' export, what is to be deleted',
        'src/MessageHandler/ChangeRegistrationPhoneHandler.php' => 'the person changes it',
        'src/MessageHandler/RenameGuestRegistrationHandler.php' => 'the person changes it by their link',
        'src/MessageHandler/EraseParticipantEmailsHandler.php' => 'deletes it 60 days after the event',
        'src/Query/GetEventsWithParticipantEmails.php' => 'which events have one to delete',
        'src/Services/ParticipantLinking/ParticipantLinksOfDeletedAccount.php' => 'deletes it with the account',
        'src/Query/GetParticipantsSheetState.php' => 'the organisers\' sheet',
        'src/Query/GetParticipantsSheetVersion.php' => 'the organisers\' sheet: a hash of it',
        'src/Results/ParticipantsSheet/ParticipantsSheetPerson.php' => 'the organisers\' sheet',
        'src/Services/ParticipantImport/SiteSnapshotReader.php' => 'the organisers\' sheet: a change is compared with it',
        'src/Services/ParticipantsSheet/Undo/ApprovalUndo.php' => 'gives it back to the row it came from, shows it to nobody: the receipt keeps only which row that was',
        'src/Services/ParticipantImport/ParticipantImportApplier.php' => 'the organisers\' sheet: the change is written',
        'templates/_page_section.html.twig' => 'another number: the organiser\'s own, on the event\'s contact section',
        'templates/page_section_form.html.twig' => 'the same, as the organiser types it',
        'templates/guest_registration/form.html.twig' => 'the person\'s own form (what is wrong with it)',
        'templates/guest_registration/link.html.twig' => 'the person\'s own page',
        'templates/_competition_registration_confirm.html.twig' => 'the person\'s own form',
        'templates/choose_registration_rounds.html.twig' => 'the person\'s own form',
    ];

    public function testOnlyTheListedFilesReadAPhoneNumber(): void
    {
        $root = dirname(__DIR__);
        $found = [];

        foreach (['src' => '/->phone\b|\b\w+\.phone\b|\bphone = NULL/', 'templates' => '/\w\.phone\b(?![.\'])/'] as $directory => $reads) {
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory)) as $file) {
                if ($file->isFile() === false) {
                    continue;
                }

                // Comments speak of phones people hold in their hands
                $code = (string) preg_replace(['~^\s*(?:\*|//|/\*\*).*$~m', '~\{#.*?#\}~s', '~\s//\s.*$~m'], '', (string) file_get_contents($file->getPathname()));

                if (preg_match($reads, $code) === 1) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        sort($found);
        $allowed = array_keys(self::ALLOWED);
        sort($allowed);

        self::assertSame($allowed, $found, 'A new reader of somebody\'s phone number - make sure only they and the organisers see it, then list it here with the reason');
    }
}
