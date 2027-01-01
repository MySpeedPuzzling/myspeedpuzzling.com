<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\OnlineCallsWhilePuzzlingLocked;
use SpeedPuzzling\Web\FormData\OnlineRoundSettingsFormData;
use SpeedPuzzling\Web\Value\OnlineCallsWhilePuzzling;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A round's online timing settings (online_round_settings, docs/features/online-competitions/): finish detection, what
 * participants report when time is up, the missing-piece rule - every choice a radio list, the organiser reads all of
 * them before choosing - and, with `video_available` (a media server is configured, LiveVideoSettings), the live video
 * switches: the puzzle cameras live, and participants seeing each other. With `detection_locked` (the round has a start -
 * OnlineRound::detectionModeLockedAt()) the finish detection is shown disabled: it keeps its value until a Reset - and
 * so is the camera mode (join-link.md §3.1, `cameraMode`: the simple timer or the camera on the puzzle - the template
 * draws its two choices as option cards). `confirmation` (§3.2): the organiser's review or automatic.
 *
 * @extends AbstractType<OnlineRoundSettingsFormData>
 */
final class OnlineRoundSettingsFormType extends AbstractType
{
    public const string LATE_TIMES_SWITCH_SHOWN = 'lateTimesSwitchShown';
    public const string EXTRA_TIME_SHOWN = 'extraTimeShown';

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('cameraMode', EnumType::class, [
            'class' => OnlineCameraMode::class,
            // The simple timer first - the default (join-link.md D3)
            'choices' => [OnlineCameraMode::None, OnlineCameraMode::Required],
            'expanded' => true,
            'label' => 'online_rounds.settings.camera_mode.label',
            'choice_label' => static fn (OnlineCameraMode $mode): string => 'online_rounds.settings.camera_mode.' . $mode->value,
            'disabled' => $options['detection_locked'] === true,
        ]);

        $builder->add('confirmation', EnumType::class, [
            'class' => OnlineConfirmation::class,
            'choices' => [OnlineConfirmation::Automatic, OnlineConfirmation::Review],
            'expanded' => true,
            'label' => 'online_rounds.settings.confirmation.label',
            'help' => 'online_rounds.settings.confirmation.help',
            'choice_label' => static fn (OnlineConfirmation $confirmation): string => 'online_rounds.settings.confirmation.' . $confirmation->value,
        ]);

        $builder->add('detectionMode', EnumType::class, [
            'class' => OnlineDetectionMode::class,
            'expanded' => true,
            'label' => 'online_rounds.settings.detection.label',
            'help' => 'online_rounds.settings.detection.how',
            'choice_label' => static fn (OnlineDetectionMode $mode): string => 'online_rounds.settings.detection.' . $mode->value,
            'disabled' => $options['detection_locked'] === true,
        ]);

        $builder->add('unfinishedMeasure', EnumType::class, [
            'class' => OnlineUnfinishedMeasure::class,
            'expanded' => true,
            'label' => 'online_rounds.settings.unfinished.label',
            'help' => 'online_rounds.settings.unfinished.help',
            'choice_label' => static fn (OnlineUnfinishedMeasure $measure): string => 'online_rounds.settings.unfinished.' . $measure->value,
        ]);

        $builder->add('missingPieceRule', EnumType::class, [
            'class' => OnlineMissingPieceRule::class,
            'expanded' => true,
            'label' => 'online_rounds.settings.missing_pieces.label',
            'help' => 'online_rounds.settings.missing_pieces.help',
            'choice_label' => static fn (OnlineMissingPieceRule $rule): string => 'online_rounds.settings.missing_pieces.' . $rule->value,
        ]);

        // venue-parts.md §2 "Publishing": counts only with automatic results (OnlineRound::publishesItselfNow())
        $builder->add('publishesItself', CheckboxType::class, [
            'required' => false,
            'label' => 'online_rounds.settings.publishing.enabled',
            'help' => 'online_rounds.settings.publishing.help',
            'label_attr' => ['class' => 'checkbox-switch'],
        ]);

        // ready-step.md: the Get ready checklist's "I'm ready" - informative, never a gate
        $builder->add('asksReady', CheckboxType::class, [
            'required' => false,
            'label' => 'online_rounds.settings.ready_step.enabled',
            'help' => 'online_rounds.settings.ready_step.help',
            'label_attr' => ['class' => 'checkbox-switch'],
        ]);

        // venue-parts.md §5 "As built: late times": "Allow late times", and for how many days after the round (No = 0 days)
        $builder->add('allowsLateTimes', CheckboxType::class, [
            'required' => false,
            'label' => 'online_rounds.settings.unofficial_days.enabled',
            // Times are sent in on the page of the organisation's online venue
            'help' => $options['has_venue'] === true ? 'online_rounds.settings.unofficial_days.help' : 'online_rounds.settings.unofficial_days.help_no_venue',
            'label_attr' => ['class' => 'checkbox-switch'],
            'attr' => ['data-online-round-settings-target' => 'lateTimes'],
        ]);

        $builder->add('unofficialDays', IntegerType::class, [
            'required' => true,
            'label' => 'online_rounds.settings.unofficial_days.label',
            'attr' => ['min' => 1, 'max' => OnlineRound::MAX_UNOFFICIAL_DAYS, 'inputmode' => 'numeric'],
            'row_attr' => ['data-online-round-settings-target' => 'lateTimesDays'],
        ]);

        // Says the page had the switch: an unticked switch sends nothing, so without it a page opened before the switch
        // existed (days only, 0 = off) would turn late times off on its next save
        $builder->add(self::LATE_TIMES_SWITCH_SHOWN, HiddenType::class, ['mapped' => false, 'data' => '1']);
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $sent = $event->getData();

            if (is_array($sent) === false || array_key_exists(self::LATE_TIMES_SWITCH_SHOWN, $sent) || array_key_exists('unofficialDays', $sent) === false) {
                return;
            }

            $days = $sent['unofficialDays'];

            if (is_numeric($days) && (int) $days > 0) {
                $sent['allowsLateTimes'] = '1';
            } elseif ($days === '0' || $days === 0) {
                unset($sent['allowsLateTimes']);
                $sent['unofficialDays'] = (string) OnlineRound::VENUE_UNOFFICIAL_DAYS;
            }

            $event->setData($sent);
        });

        // Extra time after the limit (docs/features/online-competitions/extra-time.md) - only on a round's own page
        // (`extra_time`), locked from the round's start like the camera mode (`detection_locked`)
        if ($options['extra_time'] === true) {
            $this->addExtraTime($builder, $options['detection_locked'] === true);
        }

        if ($options['video_available'] === true) {
            $builder->add('videoEnabled', CheckboxType::class, [
                'required' => false,
                'label' => 'online_rounds.settings.video.enabled',
                'help' => 'online_rounds.settings.video.enabled_help',
                'label_attr' => ['class' => 'checkbox-switch'],
            ]);

            $builder->add('participantsSeeEachOther', CheckboxType::class, [
                'required' => false,
                'label' => 'online_rounds.settings.video.see_each_other',
                'help' => 'live_video.see_each_other_help',
                'label_attr' => ['class' => 'checkbox-switch'],
            ]);

            // Everybody is asked before the start, so from then on only what shows no more than now can be chosen
            // (OnlineRound::mayChangeCallsWhilePuzzlingTo()); `calls_while_puzzling` null = the setting is not offered
            if ($options['calls_while_puzzling'] instanceof OnlineCallsWhilePuzzling) {
                $now = $options['calls_while_puzzling'];
                $locked = $options['detection_locked'] === true;
                $builder->add('callsWhilePuzzling', EnumType::class, [
                    'class' => OnlineCallsWhilePuzzling::class,
                    'choices' => array_values(array_filter(
                        OnlineCallsWhilePuzzling::offered(),
                        static fn (OnlineCallsWhilePuzzling $calls): bool => !$locked || !$calls->isMoreThan($now),
                    )),
                    'expanded' => true,
                    'label' => 'online_rounds.settings.calls.label',
                    'help' => $locked ? 'online_rounds.settings.calls.locked' : 'online_rounds.settings.calls.help',
                    'choice_label' => static fn (OnlineCallsWhilePuzzling $calls): string => 'online_rounds.settings.calls.' . $calls->value,
                    'invalid_message' => OnlineCallsWhilePuzzlingLocked::TRANSLATION_KEY,
                ]);
            }
        }
    }

    /**
     * "Extra time after the limit" and its minutes (1..60). A page from before the row (nothing of it sent, not even
     * EXTRA_TIME_SHOWN) keeps the round's extra time: an unticked switch sends nothing, so without the marker that page
     * would turn it off on its next save. Locked, every field of it is disabled, the marker too - nothing of it is read
     * and the stored value stays; a page opened before the start sends the marker, and the controller passes what it sent
     * on, so the handler refuses another value (OnlineExtraTimeLocked) instead of dropping it.
     *
     * @param FormBuilderInterface<null|OnlineRoundSettingsFormData> $builder
     */
    private function addExtraTime(FormBuilderInterface $builder, bool $locked): void
    {
        $builder->add('givesExtraTime', CheckboxType::class, [
            'required' => false,
            'label' => 'online_rounds.settings.extra_time.enabled',
            'help' => 'online_rounds.settings.extra_time.help',
            'label_attr' => ['class' => 'checkbox-switch'],
            'attr' => ['data-online-round-settings-target' => 'extraTime'],
            'disabled' => $locked,
        ]);

        $builder->add('extraMinutes', IntegerType::class, [
            'required' => true,
            'label' => 'online_rounds.settings.extra_time.minutes',
            'attr' => ['min' => 1, 'max' => OnlineRound::MAX_EXTRA_MINUTES, 'inputmode' => 'numeric'],
            'row_attr' => ['data-online-round-settings-target' => 'extraTimeMinutes'],
            'disabled' => $locked,
        ]);

        $builder->add(self::EXTRA_TIME_SHOWN, HiddenType::class, ['mapped' => false, 'data' => '1', 'disabled' => $locked]);
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $sent = $event->getData();
            $stored = $event->getForm()->getData();

            if (is_array($sent) === false || array_key_exists(self::EXTRA_TIME_SHOWN, $sent) || !$stored instanceof OnlineRoundSettingsFormData) {
                return;
            }

            unset($sent['givesExtraTime']);

            if ($stored->givesExtraTime) {
                $sent['givesExtraTime'] = '1';
            }

            $sent['extraMinutes'] = (string) ($stored->extraMinutes ?? OnlineRoundSettingsFormData::DEFAULT_EXTRA_MINUTES);
            $event->setData($sent);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OnlineRoundSettingsFormData::class,
            'video_available' => false,
            'detection_locked' => false,
            'has_venue' => false,
            'extra_time' => false,
            'calls_while_puzzling' => null,
        ]);

        $resolver->setAllowedTypes('extra_time', 'bool');
        $resolver->setAllowedTypes('video_available', 'bool');
        $resolver->setAllowedTypes('detection_locked', 'bool');
        $resolver->setAllowedTypes('has_venue', 'bool');
        $resolver->setAllowedTypes('calls_while_puzzling', ['null', OnlineCallsWhilePuzzling::class]);
    }
}
