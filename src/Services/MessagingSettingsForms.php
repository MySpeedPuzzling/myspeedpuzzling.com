<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\FormData\MessagingSettingsFormData;
use SpeedPuzzling\Web\FormType\MessagingSettingsFormType;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\QuietNoticeAnswerRepository;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\QuietNotice;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The messaging and notification switches (one `EditMessagingSettings`), a part of them on each page
 * (docs/features/notifications.md "Settings"): who may write to the player on Settings → Privacy, the bell's and the
 * e-mails' switches by topic on Notifications. Every form is filled with all the stored values and shows only the fields
 * its page names; saving sends only those - with the script only the ones that were flipped - and `null` (= keep) for
 * every other: two forms saved at the same moment start from the same stored row, and "the rest as it was" from one would
 * write back what the other just changed.
 */
readonly final class MessagingSettingsForms
{
    public function __construct(
        private FormFactoryInterface $formFactory,
        private MessageBusInterface $messageBus,
        private FeedSettingsRepository $feedSettingsRepository,
        private QuietNoticeAnswerRepository $quietNoticeAnswerRepository,
    ) {
    }

    /**
     * @param list<string> $fields the ones the page shows
     * @return FormInterface<MessagingSettingsFormData>
     */
    public function create(PlayerProfile $player, array $fields, string $name): FormInterface
    {
        return $this->formFactory->createNamed($name, MessagingSettingsFormType::class, $this->stored($player), ['fields' => $fields]);
    }

    public function stored(PlayerProfile $player): MessagingSettingsFormData
    {
        $data = MessagingSettingsFormData::fromPlayerProfile($player);

        // The bell's switches read feed_settings ("faster" and "Questions for you" are feed kinds)
        $feedSettings = $this->feedSettingsRepository->find($player->playerId);
        $data->notifyReactions = $feedSettings->notifyReactions ?? true;
        $data->notifyFaster = $feedSettings?->isKindOn(FeedCardKind::BeatYourTime, $player->rankingOptedOut)
            ?? FeedCardKind::BeatYourTime->enabledByDefault($player->rankingOptedOut);
        $data->notifyComments = $feedSettings->notifyComments ?? true;
        $data->notifyCommentReplies = $feedSettings->notifyCommentReplies ?? true;
        $data->askMeQuestions = $feedSettings?->isKindOn(FeedCardKind::Questions, $player->rankingOptedOut)
            ?? FeedCardKind::Questions->enabledByDefault($player->rankingOptedOut);
        $data->notifyQuestionAnswers = $feedSettings->notifyQuestionAnswers ?? true;
        $data->notifyFollowedTimes = $feedSettings->notifyFollowedTimes ?? true;
        $data->notifyWishlistOffers = $this->quietNoticeAnswerRepository->find($player->playerId, QuietNotice::WishlistOffers)->isOn ?? false;
        $data->notifyMonthReady = $this->quietNoticeAnswerRepository->find($player->playerId, QuietNotice::MonthReady)->isOn ?? false;
        $data->notifyYearAgo = $this->quietNoticeAnswerRepository->find($player->playerId, QuietNotice::YearAgo)->isOn ?? false;

        return $data;
    }

    /**
     * @param FormInterface<MessagingSettingsFormData> $form a submitted, valid form of create()
     * @param null|list<string> $changed SettingsAutosave::changedNames()
     */
    public function save(PlayerProfile $player, FormInterface $form, null|array $changed = null): void
    {
        $data = $form->getData();
        $meant = static fn (string $field): bool => $form->has($field)
            && ($changed === null || in_array("{$form->getName()}[{$field}]", $changed, true));

        if (array_any(array_keys($form->all()), static fn (int|string $field): bool => $meant((string) $field)) === false) {
            return;
        }

        $this->messageBus->dispatch(
            new EditMessagingSettings(
                $player->playerId,
                $meant('allowDirectMessages') ? $data->allowDirectMessages : null,
                $meant('emailNotificationsEnabled') ? $data->emailNotificationsEnabled : null,
                $meant('emailNotificationFrequency') ? $data->emailNotificationFrequency : null,
                $meant('newsletterEnabled') ? $data->newsletterEnabled : null,
                $meant('resultEmailsEnabled') ? $data->resultEmailsEnabled : null,
                $meant('contentDigestFrequency') ? $data->contentDigestFrequency : null,
                $meant('featureRequestEmails') ? $data->featureRequestEmails : null,
                $meant('partnerFinderEmails') ? $data->partnerFinderEmails : null,
                $meant('borrowRequestEmails') ? $data->borrowRequestEmails : null,
                $meant('listingRequestEmails') ? $data->listingRequestEmails : null,
                $meant('importEmails') ? $data->importEmails : null,
                $meant('notifyReactions') ? $data->notifyReactions : null,
                $meant('notifyFaster') ? $data->notifyFaster : null,
                $meant('notifyComments') ? $data->notifyComments : null,
                $meant('notifyCommentReplies') ? $data->notifyCommentReplies : null,
                $meant('askMeQuestions') ? $data->askMeQuestions : null,
                $meant('notifyQuestionAnswers') ? $data->notifyQuestionAnswers : null,
                $meant('notifyFollowedTimes') ? $data->notifyFollowedTimes : null,
                $meant('notifyWishlistOffers') ? $data->notifyWishlistOffers : null,
                $meant('notifyMonthReady') ? $data->notifyMonthReady : null,
                $meant('notifyYearAgo') ? $data->notifyYearAgo : null,
                $meant('allowStopwatchInvitations') ? $data->allowStopwatchInvitations : null,
            ),
        );
    }
}
