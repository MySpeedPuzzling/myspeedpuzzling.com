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
    // FEED_REACTIONS (docs/features/home-feed/phase-3-reactions-share.md "Settings") - filled by the controller from feed_settings
    public bool $notifyReactions = true;
    public bool $notifyFaster = true;
    // FEED_COMMENTS (docs/features/home-feed/phase-4-comments.md "Settings") - filled by the controller from feed_settings
    public bool $notifyComments = true;
    public bool $notifyCommentReplies = true;

    public static function fromPlayerProfile(PlayerProfile $playerProfile): self
    {
        $data = new self();
        $data->allowDirectMessages = $playerProfile->allowDirectMessages;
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
