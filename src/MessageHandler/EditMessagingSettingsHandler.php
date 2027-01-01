<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Message\PushNewsletterSubscriberToListmonk;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\QuietNoticeAnswerRepository;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\QuietNotice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class EditMessagingSettingsHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private MessageBusInterface $messageBus,
        private PlayerAccountEmail $playerAccountEmail,
        private FeedSettingsRepository $feedSettingsRepository,
        private QuietNoticeAnswerRepository $quietNoticeAnswerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(EditMessagingSettings $message): void
    {
        $player = $this->playerRepository->get($message->playerId);

        // Every field: null = not on the saved form, keep the stored value
        $newsletterChanged = $message->newsletterEnabled !== null && $player->newsletterEnabled !== $message->newsletterEnabled;

        if ($message->allowDirectMessages !== null) {
            $player->changeAllowDirectMessages($message->allowDirectMessages);
        }

        if ($message->allowStopwatchInvitations !== null) {
            $player->changeAllowStopwatchInvitations($message->allowStopwatchInvitations);
        }

        if ($message->emailNotificationsEnabled !== null) {
            $player->changeEmailNotificationsEnabled($message->emailNotificationsEnabled);
        }

        if ($message->emailNotificationFrequency !== null) {
            $player->changeEmailNotificationFrequency($message->emailNotificationFrequency);
        }

        if ($message->newsletterEnabled !== null) {
            $player->changeNewsletterEnabled($message->newsletterEnabled);
        }

        if ($message->resultEmailsEnabled !== null) {
            $player->changeResultEmailsEnabled($message->resultEmailsEnabled);
        }

        if ($message->contentDigestFrequency !== null) {
            $player->changeContentDigestFrequency($message->contentDigestFrequency);
        }

        if ($message->featureRequestEmails !== null) {
            $player->changeFeatureRequestEmails($message->featureRequestEmails);
        }

        if ($message->partnerFinderEmails !== null) {
            $player->changePartnerFinderEmails($message->partnerFinderEmails);
        }

        if ($message->borrowRequestEmails !== null) {
            $player->changeBorrowRequestEmails($message->borrowRequestEmails);
        }

        if ($message->listingRequestEmails !== null) {
            $player->changeListingRequestEmails($message->listingRequestEmails);
        }

        if ($message->importEmails !== null) {
            $player->changeImportEmails($message->importEmails);
        }

        if ($message->notifyReactions !== null || $message->notifyFaster !== null || $message->notifyComments !== null || $message->notifyCommentReplies !== null || $message->askMeQuestions !== null || $message->notifyQuestionAnswers !== null || $message->notifyFollowedTimes !== null) {
            $settings = $this->feedSettingsRepository->forPlayer($player);
            $now = $this->clock->now();

            if ($message->notifyReactions !== null && $settings->notifyReactions !== $message->notifyReactions) {
                $settings->changeNotifyReactions($message->notifyReactions, $now);
            }

            if ($message->notifyFaster !== null && $settings->isKindOn(FeedCardKind::BeatYourTime, $player->rankingOptedOut) !== $message->notifyFaster) {
                $settings->switchKind(FeedCardKind::BeatYourTime, $message->notifyFaster, $now);
            }

            if ($message->notifyComments !== null && $settings->notifyComments !== $message->notifyComments) {
                $settings->changeNotifyComments($message->notifyComments, $now);
            }

            if ($message->notifyCommentReplies !== null && $settings->notifyCommentReplies !== $message->notifyCommentReplies) {
                $settings->changeNotifyCommentReplies($message->notifyCommentReplies, $now);
            }

            // Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md): being asked is the feed kind `questions`
            if ($message->askMeQuestions !== null && $settings->isKindOn(FeedCardKind::Questions, $player->rankingOptedOut) !== $message->askMeQuestions) {
                $settings->switchKind(FeedCardKind::Questions, $message->askMeQuestions, $now);
            }

            if ($message->notifyQuestionAnswers !== null && $settings->notifyQuestionAnswers !== $message->notifyQuestionAnswers) {
                $settings->changeNotifyQuestionAnswers($message->notifyQuestionAnswers, $now);
            }

            if ($message->notifyFollowedTimes !== null && $settings->notifyFollowedTimes !== $message->notifyFollowedTimes) {
                $settings->changeNotifyFollowedTimes($message->notifyFollowedTimes, $now);
            }
        }

        $this->switchQuietNotice($player, QuietNotice::WishlistOffers, $message->notifyWishlistOffers);
        $this->switchQuietNotice($player, QuietNotice::MonthReady, $message->notifyMonthReady);
        $this->switchQuietNotice($player, QuietNotice::YearAgo, $message->notifyYearAgo);

        $playerEmail = $newsletterChanged ? $this->playerAccountEmail->ofPlayer($player) : null;

        if ($playerEmail !== null) {
            $this->messageBus->dispatch(new PushNewsletterSubscriberToListmonk($playerEmail));
        }
    }

    /**
     * Off and never asked is how it was before: without the script a page sends all of its switches, and a "no" nobody said would
     * keep the offer away for good (docs/features/quiet-notices.md)
     */
    private function switchQuietNotice(Player $player, QuietNotice $notice, null|bool $isOn): void
    {
        if ($isOn === null || ($isOn === false && $this->quietNoticeAnswerRepository->find($player->id->toString(), $notice) === null)) {
            return;
        }

        $this->quietNoticeAnswerRepository->answer($player, $notice, $isOn, $this->clock->now());
    }
}
