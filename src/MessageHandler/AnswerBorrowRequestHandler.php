<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\BorrowRequest;
use SpeedPuzzling\Web\Entity\BorrowRequestItem;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Exceptions\BorrowRequestNotFound;
use SpeedPuzzling\Web\Exceptions\MessagingMuted;
use SpeedPuzzling\Web\Message\AnswerBorrowRequest;
use SpeedPuzzling\Web\Message\RemovePuzzlesFromAllCollections;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Repository\BorrowRequestRepository;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserBlockRepository;
use SpeedPuzzling\Web\Services\Listmonk\ListmonkNewsletterLists;
use SpeedPuzzling\Web\Value\BorrowAnswerOutcome;
use SpeedPuzzling\Web\Query\GetLibrariansAsks;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The owner answers a borrow request (docs/features/wishlist-availability.md). Only the owner may - anybody else gets
 * the same 404 as for a request that does not exist. Only puzzles still waiting change, so a resent form changes
 * nothing. "I don't have it any more" may take the puzzle out of every collection of the owner (the existing
 * RemovePuzzlesFromAllCollections) - asking fixes outdated collections.
 *
 * The asker is told when something changed. A "yes" opens a chat from the owner's side (accepted from the start, the
 * asker asked first - StartConversation::$borrowRequestId), and so does "Reply in chat". A block either way since the
 * request was sent: the answers are kept, nobody is told and no chat opens - silently, so the owner can never tell the
 * asker blocked them. Muted messaging refuses only "Reply in chat".
 *
 * A librarian of a club's collection (organization-collections.md O30) answers the puzzles asked for from it and nothing else of
 * the request: an answer to another puzzle is as if it was not sent. Their yes opens no chat - they decide themselves whether to
 * write, which is when the asker learns their name.
 */
#[AsMessageHandler]
readonly final class AnswerBorrowRequestHandler
{
    public function __construct(
        private BorrowRequestRepository $borrowRequestRepository,
        private NotificationRepository $notificationRepository,
        private ConversationRepository $conversationRepository,
        private UserBlockRepository $userBlockRepository,
        private MessageBusInterface $messageBus,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private CollectionAccess $collectionAccess,
        private PlayerRepository $playerRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private GetLibrariansAsks $getLibrariansAsks,
    ) {
    }

    /**
     * @throws BorrowRequestNotFound
     * @throws MessagingMuted
     */
    public function __invoke(AnswerBorrowRequest $message): BorrowAnswerOutcome
    {
        $request = $this->borrowRequestRepository->get($message->requestId);
        $asker = $request->asker;
        // Who answers: the owner - or, of a club's ask, whichever member of its team or librarian does it (organization-collections.md O14, O30)
        $asLibrarian = $request->organization !== null && $this->collectionAccess->isTeamNow($request->organization->id->toString(), $message->playerId) === false;
        $theirs = $asLibrarian ? $this->getLibrariansAsks->itemIds($request->id->toString(), $message->playerId) : null;
        $owner = $this->replier($request, $message->playerId, $theirs);

        $now = $this->clock->now();
        $blocked = $this->userBlockRepository->findByBlockerAndBlocked($asker, $owner) !== null
            || $this->userBlockRepository->findByBlockerAndBlocked($owner, $asker) !== null;
        $muted = $owner->isMessagingMuted($now);

        // Refused before anything changes - the replier's own state, never the other side's
        if ($message->openChat && $muted && $blocked === false) {
            throw new MessagingMuted();
        }

        $items = array_values(array_filter(
            $this->borrowRequestRepository->itemsOf($request),
            static fn (BorrowRequestItem $item): bool => $theirs === null || in_array($item->id->toString(), $theirs, true),
        ));
        $saved = 0;
        $tooLate = 0;
        $saidYes = false;

        foreach ($items as $item) {
            $answer = BorrowRequestItemStatus::tryFrom($message->answers[$item->id->toString()] ?? '');

            if ($answer === null || $answer->isAnswer() === false) {
                continue;
            }

            if ($item->answer($answer, $owner, $now)) {
                $saved++;
                $saidYes = $saidYes || $answer === BorrowRequestItemStatus::Yes;
            } elseif ($item->status !== $answer || $item->answeredBy?->id->equals($owner->id) !== true) {
                // Not their own answer sent twice: somebody else was faster, or the asker took it back
                $tooLate++;
            }
        }

        $leavingCollection = array_values(array_map(
            static fn (BorrowRequestItem $item): string => $item->puzzle->id->toString(),
            array_filter(
                $items,
                static fn (BorrowRequestItem $item): bool => $item->status === BorrowRequestItemStatus::NotOwned
                    && in_array($item->id->toString(), $message->removeFromCollection, true),
            ),
        ));

        // A club never takes puzzles off its shelf from here (O14)
        if ($leavingCollection !== [] && $request->organization === null) {
            $this->messageBus->dispatch(new RemovePuzzlesFromAllCollections($owner->id->toString(), $leavingCollection));
        }

        $outcome = new BorrowAnswerOutcome(saved: $saved, tooLate: $tooLate);

        // Between two players a block ends it here, and nobody is told. A club's answer is the organization's: the asker
        // reads its name alone, so a block between them and whoever happened to answer keeps nothing from them (O25)
        if ($blocked && $request->organization === null) {
            return $outcome;
        }

        if ($saved > 0) {
            $this->notificationRepository->save(new Notification(
                Uuid::uuid7(),
                $asker,
                NotificationType::BorrowRequestAnswered,
                $now,
                // An organization answers as itself: the asker reads its name, not who on the team it was (O13)
                actorPlayer: $request->organization === null ? $owner : null,
                targetBorrowRequest: $request,
            ));
        }

        // The chat would be between the two themselves
        if ($blocked === false && (($saidYes && $muted === false && $asLibrarian === false) || $message->openChat)) {
            $this->openChat($request, $owner, $items, $message->locale);
        }

        return $outcome;
    }

    /**
     * @param null|list<string> $librariansItems null = not a librarian
     * @throws BorrowRequestNotFound
     */
    private function replier(BorrowRequest $request, string $playerId, null|array $librariansItems): Player
    {
        if ($request->organization === null) {
            if ($request->owner === null || $request->owner->id->toString() !== strtolower($playerId)) {
                throw new BorrowRequestNotFound();
            }

            return $request->owner;
        }

        if ($librariansItems === []) {
            throw new BorrowRequestNotFound();
        }

        return $this->playerRepository->get($playerId);
    }

    /**
     * @param list<BorrowRequestItem> $items
     */
    private function openChat(BorrowRequest $request, Player $owner, array $items, null|string $locale): void
    {
        $asker = $request->asker;

        if ($request->isReplied() && $this->conversationRepository->findAcceptedBetween($owner, $asker) !== null) {
            return;
        }

        $locale = ListmonkNewsletterLists::normalizeLocale($locale ?? $owner->locale);
        $lendable = array_values(array_filter($items, static fn (BorrowRequestItem $item): bool => $item->status === BorrowRequestItemStatus::Yes));
        // Both read the message: a puzzle a round has hidden since it was asked for is named to neither
        $puzzleIds = array_map(static fn (BorrowRequestItem $item): string => $item->puzzle->id->toString(), $lendable);
        $secret = $this->secretPuzzleAccess->hiddenFromPlayerAmong($puzzleIds, $asker->id->toString())
            + $this->secretPuzzleAccess->hiddenFromPlayerAmong($puzzleIds, $owner->id->toString());
        $secretPuzzle = $this->translator->trans('organization_collection.lend.secret_puzzle', locale: $locale);
        $yes = array_map(static fn (BorrowRequestItem $item): string => isset($secret[$item->puzzle->id->toString()]) ? $secretPuzzle : $item->puzzle->name, $lendable);
        $askerName = PlayerDisplayName::of($asker->name, $asker->code);
        $organizationName = $request->organization?->name;

        $this->messageBus->dispatch(new StartConversation(
            initiatorId: $owner->id->toString(),
            recipientId: $asker->id->toString(),
            initialMessage: $yes !== []
                // A club's yes says whose puzzles they are - the team member writes for the organization (O14)
                ? $this->translator->trans($organizationName !== null ? 'borrow_request.chat.yes_club' : 'borrow_request.chat.yes', [
                    '%name%' => $askerName,
                    '%puzzles%' => implode(', ', $yes),
                    '%organization%' => $organizationName ?? '',
                ], locale: $locale)
                : $this->translator->trans('borrow_request.chat.reply', ['%name%' => $askerName], locale: $locale),
            borrowRequestId: $request->id->toString(),
        ));

        $request->markReplied($this->clock->now());
    }
}
