<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Message\SendOnlineJoinLinkEmail;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\EmailSuppressionRepository;
use SpeedPuzzling\Web\Services\Listmonk\ListmonkNewsletterLists;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The personal link of somebody who joined through the join link and typed an e-mail address (docs/features/
 * online-competitions/join-link.md D7): one transactional e-mail per join, asked for by the person - the link without a
 * language (`compete_link`), the event, the round and its start. Read fresh after the commit: nothing when the row is
 * gone, has no link (waitlisted) or no address any more, or the address is suppressed (a bounce, a block by hand).
 * The event's and the round's names are the organiser's text - the template escapes them.
 */
#[AsMessageHandler]
readonly final class SendOnlineJoinLinkEmailHandler
{
    public const string TEMPLATE = 'emails/online_join_link.html.twig';

    public function __construct(
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionRoundRepository $roundRepository,
        private EmailSuppressionRepository $emailSuppressionRepository,
        private UrlGeneratorInterface $urlGenerator,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SendOnlineJoinLinkEmail $message): void
    {
        try {
            $participant = $this->participantRepository->get($message->participantId);
            $round = $this->roundRepository->get($message->roundId);
        } catch (CompetitionParticipantNotFound | CompetitionRoundNotFound) {
            return;
        }

        $address = $participant->email;
        $token = $participant->onlineToken;

        if ($participant->isDeleted() || $participant->isGoing() === false || $token === null || $address === null) {
            return;
        }

        if ($this->emailSuppressionRepository->findByEmail($address)?->isInEffect($this->clock->now()) === true) {
            return;
        }

        $locale = ListmonkNewsletterLists::normalizeLocale($message->locale);
        $competition = $participant->competition;

        $email = (new TemplatedEmail())
            ->to($address)
            ->locale($locale)
            ->subject($this->translator->trans('online_join_link.subject', [
                '%event%' => $competition->name,
            ], domain: 'emails', locale: $locale))
            ->htmlTemplate(self::TEMPLATE)
            ->context([
                'locale' => $locale,
                'participantName' => $participant->name,
                'eventName' => $competition->name,
                'roundName' => $round->name,
                'roundStartsAt' => $round->startsAt,
                // Joined after the start, or once it is over to solve it offline: no "which starts"
                'started' => $round->startsAt <= $this->clock->now(),
                'roundTimezone' => $round->displayTimezone(),
                'competeUrl' => $this->urlGenerator->generate('compete_link', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }
}
