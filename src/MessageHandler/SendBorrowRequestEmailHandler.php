<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\BorrowRequestItem;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\BorrowRequestNotFound;
use SpeedPuzzling\Web\Message\SendBorrowRequestEmail;
use SpeedPuzzling\Web\Query\GetLibrariansAsks;
use SpeedPuzzling\Web\Repository\BorrowRequestRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\BorrowRequest\BorrowRequestEmailsUnsubscribeUrl;
use SpeedPuzzling\Web\Services\EmailPreferencesLinkGenerator;
use SpeedPuzzling\Web\Services\Listmonk\ListmonkNewsletterLists;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The e-mail to the owner about a borrow request (docs/features/wishlist-availability.md), on the notifications stream
 * (a hard-bounced address is dropped by MailStreamRouting) with a one-click unsubscribe of
 * `player.borrow_request_emails`. Read fresh: nothing is sent when the request is gone, nothing in it still waits (the
 * asker withdrew meanwhile), the owner switched these e-mails off, or has no account e-mail.
 *
 * It names who asks - asking was their consent - and which puzzles. Nobody's e-mail address is in it: the owner answers
 * in MySpeedPuzzling.
 */
#[AsMessageHandler]
readonly final class SendBorrowRequestEmailHandler
{
    public function __construct(
        private BorrowRequestRepository $borrowRequestRepository,
        private PlayerAccountEmail $playerAccountEmail,
        private EmailPreferencesLinkGenerator $emailPreferencesLinkGenerator,
        private BorrowRequestEmailsUnsubscribeUrl $unsubscribeUrl,
        private UrlGeneratorInterface $urlGenerator,
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private GetLibrariansAsks $getLibrariansAsks,
        private PlayerRepository $playerRepository,
    ) {
    }

    public function __invoke(SendBorrowRequestEmail $message): void
    {
        try {
            $request = $this->borrowRequestRepository->get($message->requestId);
        } catch (BorrowRequestNotFound) {
            // The asker or the owner was deleted meanwhile
            return;
        }

        $asker = $request->asker;
        // A club's ask goes to each member of its team on their own - still on the team when it is sent
        $owner = $request->organization === null ? $request->owner : $this->teamRecipient($request->organization, $message->recipientId);
        $theirs = null;

        // Or to a librarian: the puzzles of the collection they look after, and not a word of the others (O30)
        if ($owner === null && $request->organization !== null && $message->recipientId !== null) {
            $theirs = $this->getLibrariansAsks->itemIds($request->id->toString(), $message->recipientId);
            $owner = $theirs !== [] ? $this->playerRepository->get($message->recipientId) : null;
        }

        if ($owner === null) {
            return;
        }

        $waiting = array_values(array_filter(
            $this->borrowRequestRepository->itemsOf($request),
            static fn (BorrowRequestItem $item): bool => $item->status === BorrowRequestItemStatus::Waiting
                && ($theirs === null || in_array($item->id->toString(), $theirs, true)),
        ));

        if ($waiting === [] || $owner->borrowRequestEmails === false) {
            return;
        }

        $ownerEmail = $this->playerAccountEmail->ofPlayer($owner);

        if ($ownerEmail === null) {
            return;
        }

        $locale = ListmonkNewsletterLists::normalizeLocale($owner->locale);
        $askerName = PlayerDisplayName::of($asker->name, $asker->code);
        $ownerId = $owner->id->toString();
        $unsubscribeUrl = $this->unsubscribeUrl->forPlayer($ownerId, $locale);

        // The thumbnails: never the picture of a puzzle still kept secret - and nothing at all of one a round has hidden since it
        // was asked for, unless the reader may see it
        $now = $this->clock->now();
        $secret = $this->secretPuzzleAccess->hiddenFromPlayerAmong(
            array_map(static fn (BorrowRequestItem $item): string => $item->puzzle->id->toString(), $waiting),
            $ownerId,
        );
        $secretPuzzle = ['image' => null, 'name' => $this->translator->trans('organization_collection.lend.secret_puzzle', locale: $locale), 'pieces' => null, 'brand' => null];

        $email = (new TemplatedEmail())
            ->from(new Address('notify@notify.myspeedpuzzling.com', 'MySpeedPuzzling'))
            ->to($ownerEmail)
            ->locale($locale)
            ->subject($this->translator->trans($request->organization !== null ? 'borrow_request.club_subject' : 'borrow_request.subject', [
                '%asker%' => $askerName,
                '%count%' => count($waiting),
                '%organization%' => $request->organization?->name,
            ], domain: 'emails', locale: $locale))
            ->htmlTemplate('emails/borrow_request.html.twig')
            ->context([
                'locale' => $locale,
                'ownerName' => PlayerDisplayName::of($owner->name, $owner->code),
                'askerName' => $askerName,
                'organizationName' => $request->organization?->name,
                'asLibrarian' => $theirs !== null,
                'puzzles' => array_map(static fn (BorrowRequestItem $item): array => isset($secret[$item->puzzle->id->toString()]) ? $secretPuzzle : [
                    'image' => $item->puzzle->isImageHiddenAt($now) ? null : $item->puzzle->image,
                    'name' => $item->puzzle->name,
                    'pieces' => $item->puzzle->piecesCount,
                    'brand' => $item->puzzle->manufacturer?->name,
                ], $waiting),
                'note' => $request->note,
                'answerUrl' => $this->urlGenerator->generate('borrow_request_detail', [
                    '_locale' => $locale,
                    'requestId' => $request->id->toString(),
                ], UrlGeneratorInterface::ABSOLUTE_URL),
                'settingsUrl' => $this->emailPreferencesLinkGenerator->forPlayer($ownerId, $ownerEmail, $locale),
                'unsubscribeUrl' => $unsubscribeUrl,
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'notifications');
        // One-click unsubscribe (RFC 8058), like the partner finder e-mails
        $email->getHeaders()->addTextHeader('List-Unsubscribe', '<' . $unsubscribeUrl . '>');
        $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

        $this->mailer->send($email);
    }

    private function teamRecipient(Organization $organization, null|string $recipientId): null|Player
    {
        foreach ($organization->teamMembers() as $member) {
            if ($member->id->toString() === $recipientId) {
                return $member;
            }
        }

        return null;
    }
}
