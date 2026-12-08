<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\ContentReportFormData;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The "Report" form (ReportContentController) - the reasons offered depend on what is reported: a picture only where
 * one can be seen (a profile's avatar, a result's photos - docs/features/result-photos.md §5)
 *
 * @extends AbstractType<ContentReportFormData>
 */
final class ContentReportFormType extends AbstractType
{
    public const int DETAILS_MAX_LENGTH = 1000;

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $type = $options['subject_type'];
        assert($type instanceof ReportedContentType);

        $privacy = $options['privacy_reason'] === true;
        $reasons = array_values(array_filter(
            ContentReportReason::cases(),
            // A gallery's words are reported here, its photos as their results (docs/features/galleries.md §4.3)
            static fn (ContentReportReason $reason): bool => match ($reason) {
                ContentReportReason::InappropriatePhoto => in_array($type, [ReportedContentType::Listing, ReportedContentType::Gallery], true) === false,
                // "Shows me without my consent" - on every form while event photos are on (§4.3)
                ContentReportReason::Privacy => $privacy,
                default => true,
            },
        ));

        $builder->add('reason', EnumType::class, [
            'class' => ContentReportReason::class,
            'choices' => $reasons,
            'label' => 'content_report.form.reason',
            'choice_label' => static fn (ContentReportReason $reason): string => 'content_report.reason.' . $reason->value,
            'expanded' => true,
            'constraints' => [
                new NotNull(),
            ],
        ]);

        $builder->add('details', TextareaType::class, [
            'label' => 'content_report.form.details',
            'help' => 'content_report.form.details_help',
            'required' => false,
            'attr' => [
                'rows' => 3,
                'maxlength' => self::DETAILS_MAX_LENGTH,
            ],
            'constraints' => [
                new Length(max: self::DETAILS_MAX_LENGTH),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ContentReportFormData::class,
            'privacy_reason' => false,
        ]);
        $resolver->setAllowedTypes('privacy_reason', 'bool');
        $resolver->setRequired('subject_type');
        $resolver->setAllowedTypes('subject_type', ReportedContentType::class);
    }
}
