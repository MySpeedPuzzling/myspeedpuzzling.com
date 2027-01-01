<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use BackedEnum;
use SpeedPuzzling\Web\FormData\MessagingSettingsFormData;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The messaging and notification switches (docs/features/notifications.md "Settings"). A page shows some of them: the ones
 * it names in `fields` (Settings → Privacy who may write to the player, a topic of the notifications what stands in it,
 * NotificationKind::fields()). The others are not in the form, so MessagingSettingsForms::save() leaves them as stored.
 *
 * @extends AbstractType<MessagingSettingsFormData>
 */
final class MessagingSettingsFormType extends AbstractType
{
    /**
     * Field => the words beside its switch, and what they do not say themselves
     */
    private const array SWITCHES = [
        'allowDirectMessages' => ['edit_profile.allow_direct_messages'],
        'allowStopwatchInvitations' => ['settings.privacy.stopwatch.label'],

        // The bell. "Faster" is the same stored switch as the card on Home (docs/features/home-feed/phase-3-reactions-share.md)
        'notifyFollowedTimes' => ['notification_settings.way_on.bell', 'edit_profile.notify_followed_times_help'],
        'notifyFaster' => ['notification_settings.way_on.bell', 'edit_profile.notify_faster_feed_help'],
        // Quiet notices (docs/features/quiet-notices.md)
        'notifyWishlistOffers' => ['notification_settings.way_on.bell'],
        'notifyMonthReady' => ['notification_settings.way_on.bell'],
        'notifyYearAgo' => ['notification_settings.way_on.bell'],
        'notifyReactions' => ['notification_settings.way_on.bell'],
        'notifyComments' => ['notification_settings.field.comments'],
        'notifyCommentReplies' => ['notification_settings.field.replies'],
        'askMeQuestions' => ['edit_profile.ask_me_questions', 'edit_profile.ask_me_questions_help'],
        'notifyQuestionAnswers' => ['notification_settings.field.answers'],

        // E-mails. The digest of unread messages is about requests and notifications too, its frequency says so
        'emailNotificationsEnabled' => ['notification_settings.way_on.email'],
        // Not about pairs and teams, only the partner finder (docs/features/partner-finder.md D6)
        'partnerFinderEmails' => ['notification_settings.way_on.email', 'partner_finder.settings.emails_help'],
        'borrowRequestEmails' => ['notification_settings.field.borrow_requests'],
        'listingRequestEmails' => ['notification_settings.field.listing_requests'],
        'resultEmailsEnabled' => ['notification_settings.way_on.email'],
        'importEmails' => ['notification_settings.field.import_emails', 'data_import.settings.emails_help'],
        'newsletterEnabled' => ['notification_settings.way_on.email'],
    ];

    private const array CHOICES = ['emailNotificationFrequency', 'contentDigestFrequency', 'featureRequestEmails'];

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $fields */
        $fields = $options['fields'];

        foreach ($fields as $field) {
            match ($field) {
                'emailNotificationFrequency' => $builder->add($field, EnumType::class, [
                    'class' => EmailNotificationFrequency::class,
                    'label' => 'edit_profile.email_notification_frequency',
                    'help' => 'edit_profile.email_frequency_help',
                    'choice_label' => self::frequencyWords(...),
                ]),
                'contentDigestFrequency' => $builder->add($field, EnumType::class, [
                    'class' => ContentDigestFrequency::class,
                    'label' => 'activity_digest.settings.label',
                    'choice_label' => static fn (ContentDigestFrequency $frequency): string => $frequency->translationKey(),
                ]),
                'featureRequestEmails' => $builder->add($field, EnumType::class, [
                    'class' => FeatureRequestEmails::class,
                    'label' => 'edit_profile.feature_request_emails',
                    'help' => 'edit_profile.feature_request_emails_help',
                    'expanded' => true,
                    'choice_label' => static fn (FeatureRequestEmails $choice): string => $choice->translationKey(),
                    // The feature request list and older pages link here (#feature-request-emails)
                    'row_attr' => ['id' => 'feature-request-emails'],
                ]),
                default => $builder->add($field, CheckboxType::class, [
                    'label' => self::SWITCHES[$field][0],
                    'help' => self::SWITCHES[$field][1] ?? null,
                    'required' => false,
                ]),
            };
        }

        // A choice always sends its value. One that is missing was not on the page (opened before we added it): it stays as stored
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($fields): void {
            $sent = $event->getData();

            if (!is_array($sent)) {
                return;
            }

            foreach (array_intersect(self::CHOICES, $fields) as $choice) {
                $stored = $event->getForm()->get($choice)->getData();

                if (!isset($sent[$choice]) && $stored instanceof BackedEnum) {
                    $sent[$choice] = $stored->value;
                }
            }

            $event->setData($sent);
        });
    }

    private static function frequencyWords(EmailNotificationFrequency $frequency): string
    {
        return match ($frequency) {
            EmailNotificationFrequency::SixHours => 'edit_profile.frequency_6_hours',
            EmailNotificationFrequency::TwelveHours => 'edit_profile.frequency_12_hours',
            EmailNotificationFrequency::TwentyFourHours => 'edit_profile.frequency_24_hours',
            EmailNotificationFrequency::FortyEightHours => 'edit_profile.frequency_48_hours',
            EmailNotificationFrequency::OneWeek => 'edit_profile.frequency_1_week',
        };
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => MessagingSettingsFormData::class,
        ]);

        $resolver->setRequired('fields');
        $resolver->setAllowedTypes('fields', 'string[]');
        $resolver->setAllowedValues('fields', static function (array $fields): bool {
            /** @var list<string> $fields */
            return array_diff($fields, self::allFields()) === [];
        });
    }

    /**
     * @return list<string>
     */
    public static function allFields(): array
    {
        return [...array_keys(self::SWITCHES), ...self::CHOICES];
    }
}
