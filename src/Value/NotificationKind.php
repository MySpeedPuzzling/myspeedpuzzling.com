<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a player can be told about: one card per kind on its topic's page of Settings → Notifications
 * (docs/features/notifications.md "Settings"), with every way it takes - the bell, the phone, e-mail. The only place that
 * says what stands where: the pages, the line of ways on the first page and what a form may save all read it.
 *
 * The cases stand in the order of the page, the ones that are off by default last in their topic. A new PushCategory or a
 * new field of MessagingSettingsFormType gets its place here (NotificationKindTest).
 */
enum NotificationKind: string
{
    case EventTomorrow = 'event_tomorrow';
    case RoundSoon = 'round_soon';
    case Waitlist = 'waitlist';
    case Events = 'events';

    case Messages = 'messages';
    case Together = 'together';
    case AddedWithYou = 'added_with_you';
    case Marketplace = 'marketplace';
    case WishlistOffers = 'wishlist_offers';
    case Faster = 'faster';
    case Followed = 'followed';

    case Reactions = 'reactions';
    case Comments = 'comments';
    case StopwatchRunning = 'stopwatch_running';
    case ResultsTwice = 'results_twice';
    case ActivityEmail = 'activity_email';
    case MonthReady = 'month_ready';
    case YearAgo = 'year_ago';

    case Questions = 'questions';
    case Catalogue = 'catalogue';

    case Newsletter = 'newsletter';
    case FeatureRequests = 'feature_requests';

    case LockScreenStopwatch = 'lock_screen_stopwatch';
    case LockScreenCompetitions = 'lock_screen_competitions';
    case LockScreenBestTime = 'lock_screen_best_time';

    public function topic(): NotificationTopic
    {
        return match ($this) {
            self::EventTomorrow, self::RoundSoon, self::Waitlist, self::Events => NotificationTopic::Events,
            self::Messages, self::Together, self::AddedWithYou, self::Marketplace, self::WishlistOffers, self::Faster, self::Followed => NotificationTopic::Puzzlers,
            self::Reactions, self::Comments, self::StopwatchRunning, self::ResultsTwice, self::ActivityEmail, self::MonthReady, self::YearAgo => NotificationTopic::Puzzling,
            self::Questions, self::Catalogue => NotificationTopic::Puzzles,
            self::Newsletter, self::FeatureRequests => NotificationTopic::News,
            self::LockScreenStopwatch, self::LockScreenCompetitions, self::LockScreenBestTime => NotificationTopic::LockScreen,
        };
    }

    /**
     * No message at all: what the phone's lock screen shows while something runs (docs/features/mobile-apps/lock-screen.md)
     */
    public function lockScreen(): null|LockScreenSwitch
    {
        return match ($this) {
            self::LockScreenStopwatch => LockScreenSwitch::Stopwatch,
            self::LockScreenCompetitions => LockScreenSwitch::Competitions,
            self::LockScreenBestTime => LockScreenSwitch::BestTime,
            default => null,
        };
    }

    /**
     * The switch "On your phone" - null for what comes by e-mail only
     */
    public function push(): null|PushCategory
    {
        return PushCategory::tryFrom($this->value);
    }

    /**
     * Its switches of the bell, fields of MessagingSettingsFormType
     *
     * @return list<string>
     */
    public function bellFields(): array
    {
        return match ($this) {
            self::WishlistOffers => ['notifyWishlistOffers'],
            self::MonthReady => ['notifyMonthReady'],
            self::YearAgo => ['notifyYearAgo'],
            self::Faster => ['notifyFaster'],
            self::Followed => ['notifyFollowedTimes'],
            self::Reactions => ['notifyReactions'],
            self::Comments => ['notifyComments', 'notifyCommentReplies'],
            self::Questions => ['askMeQuestions', 'notifyQuestionAnswers'],
            default => [],
        };
    }

    /**
     * It always reaches the bell: said, not switchable
     */
    public function isAlwaysInBell(): bool
    {
        return $this->push() !== null && $this->bellFields() === [];
    }

    /**
     * A push is a line of the bell on its way out: switched off there, nothing reaches the phone either
     */
    public function phoneNeedsBell(): bool
    {
        return $this->push() !== null && count($this->bellFields()) === 1;
    }

    /**
     * Its switches and choices of the e-mails, fields of MessagingSettingsFormType
     *
     * @return list<string>
     */
    public function emailFields(): array
    {
        return match ($this) {
            self::Messages => ['emailNotificationsEnabled', 'emailNotificationFrequency'],
            self::Together => ['partnerFinderEmails'],
            self::Marketplace => ['borrowRequestEmails', 'listingRequestEmails'],
            self::ResultsTwice => ['resultEmailsEnabled'],
            // The import's end is news of this kind in the bell and on the phone (PushCategory::Events)
            self::Events => ['importEmails'],
            self::ActivityEmail => ['contentDigestFrequency'],
            self::Newsletter => ['newsletterEnabled'],
            self::FeatureRequests => ['featureRequestEmails'],
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    public function fields(): array
    {
        return [...$this->bellFields(), ...$this->emailFields()];
    }

    /**
     * @param list<self> $kinds
     * @return list<string>
     */
    public static function fieldsOf(array $kinds): array
    {
        return array_merge(...array_map(static fn (self $kind): array => $kind->fields(), $kinds));
    }

    /**
     * @param list<self> $kinds
     * @return list<PushCategory>
     */
    public static function pushCategories(array $kinds): array
    {
        return array_values(array_filter(array_map(static fn (self $kind): null|PushCategory => $kind->push(), $kinds)));
    }

    public function nameKey(): string
    {
        return match ($this) {
            self::ResultsTwice, self::LockScreenStopwatch, self::LockScreenCompetitions, self::LockScreenBestTime => "notification_settings.kind.{$this->value}",
            self::ActivityEmail => 'activity_digest.settings.label',
            self::Newsletter => 'edit_profile.newsletter_enabled',
            self::FeatureRequests => 'edit_profile.feature_request_emails',
            default => "native_app.push.categories.{$this->value}.label",
        };
    }

    /**
     * The line under the name - null where each way says its own
     */
    public function helpKey(): null|string
    {
        return match ($this) {
            self::Followed => null,
            self::ResultsTwice => 'edit_profile.result_emails_help',
            self::ActivityEmail => 'activity_digest.settings.help',
            self::Newsletter => 'edit_profile.newsletter_help',
            self::FeatureRequests => 'edit_profile.feature_request_emails_help',
            self::LockScreenStopwatch, self::LockScreenCompetitions, self::LockScreenBestTime => "notification_settings.kind.{$this->value}_help",
            default => "native_app.push.categories.{$this->value}.help",
        };
    }

    /**
     * What the switch of the phone alone needs said
     */
    public function phoneHelpKey(): null|string
    {
        return match ($this) {
            self::Followed => 'native_app.push.categories.followed.help',
            // push_reactions_per_player in config/packages/rate_limiter.php
            self::Reactions => 'notification_settings.phone_help.reactions',
            default => null,
        };
    }
}
