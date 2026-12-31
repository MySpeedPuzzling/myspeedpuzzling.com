<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\SendAnswerReminder;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Repository\GuestRegistrationRepository;
use SpeedPuzzling\Web\Services\AnswerReminderEmails;
use SpeedPuzzling\Web\Services\AnswerReminders;
use SpeedPuzzling\Web\Services\AnswerRemindersRefusalUrl;
use SpeedPuzzling\Web\Services\GuestRegistrationLinks;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The e-mail about missing answers (docs/features/competitions-management/registration.md "Asking by e-mail"). Everything is asked
 * again first: they may have answered, left, said no or moved to another address while it waited in the queue. No reply-to: the
 * organisers' addresses stay private, so it says where to answer. A complaint about it: ProcessSesEventHandler, by EMAIL_TYPE.
 */
#[AsMessageHandler]
readonly final class SendAnswerReminderHandler
{
    // The template's name (EmailAuditSubscriber)
    public const string EMAIL_TYPE = 'answer_reminder';

    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private GuestRegistrationRepository $guestRegistrationRepository,
        private EmailSuppressionRepository $emailSuppressionRepository,
        private AnswerReminders $answerReminders,
        private AnswerReminderEmails $emails,
        private GuestRegistrationLinks $guestLinks,
        private AnswerRemindersRefusalUrl $refusalUrl,
        private UrlGeneratorInterface $urlGenerator,
        private MailerInterface $mailer,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SendAnswerReminder $message): void
    {
        try {
            $participant = $this->participantRepository->get($message->participantId);
        } catch (CompetitionParticipantNotFound) {
            return;
        }

        $person = $this->answerReminders->ofPerson($participant->competition, $participant->id->toString());

        if ($person === null || $person->address !== $message->email) {
            return;
        }

        if ($this->emailSuppressionRepository->findByEmail($message->email)?->holdsBackAnswerReminders($this->clock->now()) === true) {
            return;
        }

        $locale = $person->locale;
        $guest = $participant->player === null ? $this->guestRegistrationRepository->findOfParticipant($message->participantId) : null;
        $refusalUrl = $this->refusalUrl->forParticipant($person->participantId, $locale);
        $words = $this->emails->of($person, $participant->competition, $locale);

        $email = (new TemplatedEmail())
            ->to($message->email)
            ->locale($locale)
            ->subject($words->subject)
            ->htmlTemplate('emails/' . self::EMAIL_TYPE . '.html.twig')
            ->context([
                'locale' => $locale,
                'words' => $words,
                'eventName' => $participant->competition->name,
                'answerUrl' => $guest !== null
                    ? $this->guestLinks->of($guest, $locale)
                    : $this->urlGenerator->generate('my_registration', ['competitionId' => $participant->competition->id->toString(), '_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL),
                'refusalUrl' => $refusalUrl,
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');
        $email->getHeaders()->addTextHeader('List-Unsubscribe', '<' . $refusalUrl . '>');
        $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

        $this->mailer->send($email);
    }
}
