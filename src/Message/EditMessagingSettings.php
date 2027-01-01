<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;

readonly final class EditMessagingSettings
{
    public function __construct(
        public string $playerId,
        /**
         * Null = not meant, keep the stored value: not on the page that was saved, or not flipped
         * (docs/features/notifications.md "Settings"), so two pages saved at once cannot undo each other
         */
        public null|bool $allowDirectMessages,
        public null|bool $emailNotificationsEnabled,
        public null|EmailNotificationFrequency $emailNotificationFrequency,
        public null|bool $newsletterEnabled,
        public null|bool $resultEmailsEnabled,
        /** Null = field not shown (feature-flagged), keep the stored preference. */
        public null|ContentDigestFrequency $contentDigestFrequency = null,
        /** Null = not on the form, keep the stored preference */
        public null|FeatureRequestEmails $featureRequestEmails = null,
        /** Null = not on the form, keep the stored preference (docs/features/partner-finder.md D6) */
        public null|bool $partnerFinderEmails = null,
        /** Null = not on the form, keep the stored preference (docs/features/wishlist-availability.md) */
        public null|bool $borrowRequestEmails = null,
        /** Null = not on the form, keep the stored preference (docs/features/marketplace/12-listing-requests.md) */
        public null|bool $listingRequestEmails = null,
        /** Null = not on the form, keep the stored preference (docs/features/data-import/adding.md) */
        public null|bool $importEmails = null,
        /** Null = not on the form (applause hidden for the player), keep the stored preference (feed_settings.notify_reactions) */
        public null|bool $notifyReactions = null,
        /** Null = not on the form, keep it - the same stored switch as Customize feed's "Someone was faster than you" */
        public null|bool $notifyFaster = null,
        /** Null = not on the form (comments hidden for the player), keep (feed_settings.notify_comments) */
        public null|bool $notifyComments = null,
        /** Null = not on the form (comments hidden for the player), keep (feed_settings.notify_comment_replies) */
        public null|bool $notifyCommentReplies = null,
        /** Null = not on the form (puzzle Q&A hidden), keep - the same stored switch as Customize feed's "Questions for you" */
        public null|bool $askMeQuestions = null,
        /** Null = not on the form (puzzle Q&A hidden), keep (feed_settings.notify_question_answers) */
        public null|bool $notifyQuestionAnswers = null,
        /** Null = not on the form, keep the stored preference (feed_settings.notify_followed_times) */
        public null|bool $notifyFollowedTimes = null,
        /** Null = not on the form, keep the stored answer (docs/features/quiet-notices.md) */
        public null|bool $notifyWishlistOffers = null,
        public null|bool $notifyMonthReady = null,
        public null|bool $notifyYearAgo = null,
        /** Null = not on the form, keep the stored preference (docs/features/stopwatch.md "The invitation") */
        public null|bool $allowStopwatchInvitations = null,
    ) {
    }
}
