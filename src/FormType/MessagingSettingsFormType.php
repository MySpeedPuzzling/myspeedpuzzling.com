<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\MessagingSettingsFormData;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<MessagingSettingsFormData>
 */
final class MessagingSettingsFormType extends AbstractType
{
    public const string SECTION_MESSAGES = 'messages';
    public const string SECTION_IN_APP = 'in_app';
    public const string SECTION_EMAIL = 'email';

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // One part of the settings per form (docs/features/notifications.md "Settings"): `messages` on Edit profile,
        // `in_app` and `email` on the Notification settings page. The fields of the other parts are not in the form, and
        // MessagingSettingsForms::save() sends them as null - EditMessagingSettings keeps their stored values
        $section = $options['section'];

        if ($section === self::SECTION_MESSAGES) {
            $builder->add('allowDirectMessages', CheckboxType::class, [
                'label' => 'edit_profile.allow_direct_messages',
                'required' => false,
            ]);

            return;
        }

        if ($section === self::SECTION_IN_APP) {
            $this->addInAppFields($builder, $options);

            return;
        }

        $builder->add('emailNotificationsEnabled', CheckboxType::class, [
            'label' => 'edit_profile.email_notifications',
            'required' => false,
        ]);

        $builder->add('emailNotificationFrequency', EnumType::class, [
            'class' => EmailNotificationFrequency::class,
            'label' => 'edit_profile.email_notification_frequency',
            'help' => 'edit_profile.email_frequency_help',
            'choice_label' => static fn (EmailNotificationFrequency $frequency): string => match ($frequency) {
                EmailNotificationFrequency::SixHours => 'edit_profile.frequency_6_hours',
                EmailNotificationFrequency::TwelveHours => 'edit_profile.frequency_12_hours',
                EmailNotificationFrequency::TwentyFourHours => 'edit_profile.frequency_24_hours',
                EmailNotificationFrequency::FortyEightHours => 'edit_profile.frequency_48_hours',
                EmailNotificationFrequency::OneWeek => 'edit_profile.frequency_1_week',
            },
        ]);

        $builder->add('newsletterEnabled', CheckboxType::class, [
            'label' => 'edit_profile.newsletter_enabled',
            'help' => 'edit_profile.newsletter_help',
            'required' => false,
        ]);

        $builder->add('resultEmailsEnabled', CheckboxType::class, [
            'label' => 'edit_profile.result_emails_enabled',
            'help' => 'edit_profile.result_emails_help',
            'required' => false,
        ]);

        // docs/features/partner-finder.md D6 - e-mails about "I'd like to puzzle with you" on the player's listings
        $builder->add('partnerFinderEmails', CheckboxType::class, [
            'label' => 'partner_finder.settings.emails_label',
            'help' => 'partner_finder.settings.emails_help',
            'required' => false,
        ]);

        // docs/features/wishlist-availability.md - e-mails about somebody asking to borrow puzzles from the player
        $builder->add('borrowRequestEmails', CheckboxType::class, [
            'label' => 'borrow_request.settings.emails_label',
            'help' => 'borrow_request.settings.emails_help',
            'required' => false,
        ]);

        // docs/features/marketplace/12-listing-requests.md - e-mails about somebody asking for puzzles of the player's sell/swap list
        $builder->add('listingRequestEmails', CheckboxType::class, [
            'label' => 'listing_request.settings.emails_label',
            'help' => 'listing_request.settings.emails_help',
            'required' => false,
        ]);

        // docs/features/data-import/adding.md - the e-mail saying an "Add" of a spreadsheet import is done
        $builder->add('importEmails', CheckboxType::class, [
            'label' => 'data_import.settings.emails_label',
            'help' => 'data_import.settings.emails_help',
            'required' => false,
        ]);

        $builder->add('featureRequestEmails', EnumType::class, [
            'class' => FeatureRequestEmails::class,
            'label' => 'edit_profile.feature_request_emails',
            'help' => 'edit_profile.feature_request_emails_help',
            'expanded' => true,
            'choice_label' => static fn (FeatureRequestEmails $choice): string => $choice->translationKey(),
            // The list page links here (#feature-request-emails)
            'row_attr' => ['id' => 'feature-request-emails'],
        ]);

        // The activity digest e-mail - shown once the XP launch switch is on (XpFeatureGate), admins before
        if ($options['show_content_digest'] === true) {
            $builder->add('contentDigestFrequency', EnumType::class, [
                'class' => ContentDigestFrequency::class,
                'label' => 'activity_digest.settings.label',
                'help' => 'activity_digest.settings.help',
                'choice_label' => static fn (ContentDigestFrequency $frequency): string => $frequency->translationKey(),
            ]);
        }
    }

    /**
     * @param FormBuilderInterface<MessagingSettingsFormData|null> $builder
     * @param mixed[] $options
     */
    private function addInAppFields(FormBuilderInterface $builder, array $options): void
    {
        // 99.7 % of the bell's rows - first, the one switch most people come here for
        $builder->add('notifyFollowedTimes', CheckboxType::class, [
            'label' => 'edit_profile.notify_followed_times',
            'help' => 'edit_profile.notify_followed_times_help',
            'required' => false,
        ]);

        // In MySpeedPuzzling: reactions to my results and "Someone was faster than me" (bell + push - docs/features/
        // home-feed/phase-3-reactions-share.md "Settings"); the second is the same stored switch as Customize feed's beat
        // card. "Reactions to my results" only while applause is shown to the player (docs/features/home-feed/
        // phase-4-comments.md: an opted-out player sees no setting of it - the stored value is kept)
        if ($options['show_reactions_notify'] === true) {
            $builder->add('notifyReactions', CheckboxType::class, [
                'label' => 'edit_profile.notify_reactions',
                'help' => 'edit_profile.notify_reactions_help',
                'required' => false,
            ]);
        }

        // Comments (not opted out, docs/features/home-feed/phase-4-comments.md "Settings")
        if ($options['show_comments'] === true) {
            $builder->add('notifyComments', CheckboxType::class, [
                'label' => 'edit_profile.notify_comments',
                'help' => 'edit_profile.notify_comments_help',
                'required' => false,
            ]);
            $builder->add('notifyCommentReplies', CheckboxType::class, [
                'label' => 'edit_profile.notify_comment_replies',
                'help' => 'edit_profile.notify_comment_replies_help',
                'required' => false,
            ]);
        }

        // Puzzle Q&A (FEED_QA, docs/features/home-feed/phase-5-puzzle-qa.md "The decision points")
        if ($options['show_puzzle_qa'] === true) {
            $builder->add('askMeQuestions', CheckboxType::class, [
                'label' => 'edit_profile.ask_me_questions',
                'help' => 'edit_profile.ask_me_questions_help',
                'required' => false,
            ]);
            $builder->add('notifyQuestionAnswers', CheckboxType::class, [
                'label' => 'edit_profile.notify_question_answers',
                'help' => 'edit_profile.notify_question_answers_help',
                'required' => false,
            ]);
        }

        $builder->add('notifyFaster', CheckboxType::class, [
            'label' => 'edit_profile.notify_faster',
            'help' => 'edit_profile.notify_faster_feed_help',
            'required' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => MessagingSettingsFormData::class,
            'show_content_digest' => false,
            'show_reactions_notify' => false,
            'show_comments' => false,
            'show_puzzle_qa' => false,
        ]);

        $resolver->setRequired('section');
        $resolver->setAllowedValues('section', [self::SECTION_MESSAGES, self::SECTION_IN_APP, self::SECTION_EMAIL]);

        $resolver->setAllowedTypes('show_content_digest', 'bool');
        $resolver->setAllowedTypes('show_reactions_notify', 'bool');
        $resolver->setAllowedTypes('show_comments', 'bool');
        $resolver->setAllowedTypes('show_puzzle_qa', 'bool');
    }
}
