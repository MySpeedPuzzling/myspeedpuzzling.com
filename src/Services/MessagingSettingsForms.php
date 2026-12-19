<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\FormData\MessagingSettingsFormData;
use SpeedPuzzling\Web\FormType\MessagingSettingsFormType;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Value\FeedCardKind;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The messaging and notification switches (one `EditMessagingSettings`), split into parts (docs/features/notifications.md
 * "Settings"): "Let others message me" on Edit profile, the bell's switches and the e-mail switches on the Notification
 * settings page. Every part's form is filled with all the stored values and shows only its own fields; saving one part
 * sends only its own fields and `null` (= keep) for every other - two parts saved at the same moment start from the same
 * stored row, and "the rest as it was" from one would write back what the other just changed.
 */
readonly final class MessagingSettingsForms
{
    public function __construct(
        private FormFactoryInterface $formFactory,
        private MessageBusInterface $messageBus,
        private XpFeatureGate $xpFeatureGate,
        private ReactionsVisibility $reactionsVisibility,
        private CommentsVisibility $commentsVisibility,
        private PuzzleQaFeature $puzzleQaFeature,
        private FeedSettingsRepository $feedSettingsRepository,
    ) {
    }

    /**
     * @param MessagingSettingsFormType::SECTION_* $section
     * @return FormInterface<MessagingSettingsFormData>
     */
    public function create(PlayerProfile $player, string $section, string $name): FormInterface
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

        return $this->formFactory->createNamed($name, MessagingSettingsFormType::class, $data, [
            'section' => $section,
            // A part of a hidden feature shows no switch of it - the stored value is kept (phase-4-comments.md)
            'show_content_digest' => $this->xpFeatureGate->isVisibleFor($player),
            'show_reactions_notify' => $this->reactionsVisibility->forViewer(),
            'show_comments' => $this->commentsVisibility->forViewer(),
            'show_puzzle_qa' => $this->puzzleQaFeature->isVisible(),
        ]);
    }

    /**
     * @param FormInterface<MessagingSettingsFormData> $form a submitted, valid form of create()
     */
    public function save(PlayerProfile $player, FormInterface $form): void
    {
        $data = $form->getData();

        $shown = static fn (string $field): bool => $form->has($field);

        $this->messageBus->dispatch(
            new EditMessagingSettings(
                $player->playerId,
                $shown('allowDirectMessages') ? $data->allowDirectMessages : null,
                $shown('emailNotificationsEnabled') ? $data->emailNotificationsEnabled : null,
                $shown('emailNotificationFrequency') ? $data->emailNotificationFrequency : null,
                $shown('newsletterEnabled') ? $data->newsletterEnabled : null,
                $shown('resultEmailsEnabled') ? $data->resultEmailsEnabled : null,
                $shown('contentDigestFrequency') ? $data->contentDigestFrequency : null,
                $shown('featureRequestEmails') ? $data->featureRequestEmails : null,
                $shown('partnerFinderEmails') ? $data->partnerFinderEmails : null,
                $shown('borrowRequestEmails') ? $data->borrowRequestEmails : null,
                $shown('listingRequestEmails') ? $data->listingRequestEmails : null,
                $shown('importEmails') ? $data->importEmails : null,
                $shown('notifyReactions') ? $data->notifyReactions : null,
                $shown('notifyFaster') ? $data->notifyFaster : null,
                $shown('notifyComments') ? $data->notifyComments : null,
                $shown('notifyCommentReplies') ? $data->notifyCommentReplies : null,
                $shown('askMeQuestions') ? $data->askMeQuestions : null,
                $shown('notifyQuestionAnswers') ? $data->notifyQuestionAnswers : null,
                $shown('notifyFollowedTimes') ? $data->notifyFollowedTimes : null,
            ),
        );
    }
}
