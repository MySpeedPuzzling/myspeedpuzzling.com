<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotFound;
use SpeedPuzzling\Web\Message\SendCompetitionJoinInviteEmail;
use SpeedPuzzling\Web\Repository\CompetitionJoinInviteRepository;
use SpeedPuzzling\Web\Services\DigestEmailsUnsubscribeUrl;
use SpeedPuzzling\Web\Services\EmailPreferencesLinkGenerator;
use SpeedPuzzling\Web\Services\Listmonk\ListmonkNewsletterLists;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The e-mail beside the CompetitionJoinInvited notification (docs/features/online-competitions/join-link.md D5): "<joiner>
 * picked you as their partner" with a button to the answer page. Only while the invite waits, only to a player who keeps
 * e-mails for notifications on (`player.email_notifications_enabled` - the digest's switch, whose one-click unsubscribe
 * the e-mail carries), on the notifications stream (a hard-bounced address is dropped by MailStreamRouting). It names
 * the joiner - a private one too: picking was their own act, like a partner request.
 */
#[AsMessageHandler]
readonly final class SendCompetitionJoinInviteEmailHandler
{
    public function __construct(
        private CompetitionJoinInviteRepository $joinInviteRepository,
        private PlayerAccountEmail $playerAccountEmail,
        private EmailPreferencesLinkGenerator $emailPreferencesLinkGenerator,
        private DigestEmailsUnsubscribeUrl $unsubscribeUrl,
        private UrlGeneratorInterface $urlGenerator,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(SendCompetitionJoinInviteEmail $message): void
    {
        try {
            $invite = $this->joinInviteRepository->get($message->inviteId);
        } catch (CompetitionJoinInviteNotFound) {
            return;
        }

        $receiver = $invite->invitedPlayer;
        $sender = $invite->invitedByPlayer;

        if ($invite->isAnswered() || $sender === null || $receiver->emailNotificationsEnabled === false) {
            return;
        }

        $address = $this->playerAccountEmail->ofPlayer($receiver);

        if ($address === null) {
            return;
        }

        $locale = ListmonkNewsletterLists::normalizeLocale($receiver->locale);
        $receiverId = $receiver->id->toString();
        $memberRound = $invite->participantRound;
        $senderName = PlayerDisplayName::of($sender->name, $sender->code);
        $unsubscribeUrl = $this->unsubscribeUrl->forPlayer($receiverId, $locale);

        $email = (new TemplatedEmail())
            ->from(new Address('notify@notify.myspeedpuzzling.com', 'MySpeedPuzzling'))
            ->to($address)
            ->locale($locale)
            ->subject($this->translator->trans('competition_join_invite.subject', [
                '%sender%' => $senderName,
                '%event%' => $memberRound->round->competition->name,
            ], domain: 'emails', locale: $locale))
            ->htmlTemplate('emails/competition_join_invite.html.twig')
            ->context([
                'locale' => $locale,
                'receiverName' => PlayerDisplayName::of($receiver->name, $receiver->code),
                'senderName' => $senderName,
                'eventName' => $memberRound->round->competition->name,
                'roundName' => $memberRound->round->name,
                'teamName' => $memberRound->team?->name,
                'answerUrl' => $this->urlGenerator->generate('competition_join_invite', [
                    '_locale' => $locale,
                    'participantId' => $memberRound->participant->id->toString(),
                ], UrlGeneratorInterface::ABSOLUTE_URL),
                'settingsUrl' => $this->emailPreferencesLinkGenerator->forPlayer($receiverId, $address, $locale),
                'unsubscribeUrl' => $unsubscribeUrl,
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'notifications');
        $email->getHeaders()->addTextHeader('List-Unsubscribe', '<' . $unsubscribeUrl . '>');
        $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

        $this->mailer->send($email);
    }
}
