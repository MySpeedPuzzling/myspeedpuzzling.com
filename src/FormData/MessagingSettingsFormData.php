<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;

final class MessagingSettingsFormData
{
    public bool $allowDirectMessages = true;
    public bool $allowStopwatchInvitations = true;
    public bool $emailNotificationsEnabled = true;
    public EmailNotificationFrequency $emailNotificationFrequency = EmailNotificationFrequency::TwentyFourHours;
    public bool $newsletterEnabled = true;
    public bool $resultEmailsEnabled = true;
    public bool $partnerFinderEmails = true;
    public bool $borrowRequestEmails = true;
    public bool $listingRequestEmails = true;
    public bool $importEmails = true;
    public FeatureRequestEmails $featureRequestEmails = FeatureRequestEmails::Upvoted;
    public ContentDigestFrequency $contentDigestFrequency = ContentDigestFrequency::Weekly;
    // Applause (docs/features/home-feed/phase-3-reactions-share.md "Settings") - filled by the controller from feed_settings
    public bool $notifyReactions = true;
    public bool $notifyFaster = true;
    // Comments (docs/features/home-feed/phase-4-comments.md "Settings") - filled by the controller from feed_settings
    public bool $notifyComments = true;
    public bool $notifyCommentReplies = true;
    // FEED_QA (docs/features/home-feed/phase-5-puzzle-qa.md): "Ask me about puzzles I solved" (= Customize feed's
    // "Questions for you", the kind `questions`) and "Answers to my questions" - filled by the controller
    public bool $askMeQuestions = true;
    public bool $notifyQuestionAnswers = true;
    // New times from puzzlers the player follows (docs/features/notifications.md "Settings") - filled from feed_settings
    public bool $notifyFollowedTimes = true;

    // Off until the player says yes (docs/features/quiet-notices.md) - filled from quiet_notice_answer
    public bool $notifyWishlistOffers = false;
    public bool $notifyMonthReady = false;
    public bool $notifyYearAgo = false;

    public static function fromPlayerProfile(PlayerProfile $playerProfile): self
    {
        $data = new self();
        $data->allowDirectMessages = $playerProfile->allowDirectMessages;
        $data->allowStopwatchInvitations = $playerProfile->allowStopwatchInvitations;
        $data->emailNotificationsEnabled = $playerProfile->emailNotificationsEnabled;
        $data->emailNotificationFrequency = $playerProfile->emailNotificationFrequency;
        $data->newsletterEnabled = $playerProfile->newsletterEnabled;
        $data->resultEmailsEnabled = $playerProfile->resultEmailsEnabled;
        $data->partnerFinderEmails = $playerProfile->partnerFinderEmails;
        $data->borrowRequestEmails = $playerProfile->borrowRequestEmails;
        $data->listingRequestEmails = $playerProfile->listingRequestEmails;
        $data->importEmails = $playerProfile->importEmails;
        $data->featureRequestEmails = $playerProfile->featureRequestEmails;
        $data->contentDigestFrequency = $playerProfile->contentDigestFrequency;

        return $data;
    }
}
