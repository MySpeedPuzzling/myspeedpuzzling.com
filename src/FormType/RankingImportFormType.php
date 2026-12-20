<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\RankingImportFormData;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\ParticipantFileFormat;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<RankingImportFormData>
 */
final class RankingImportFormType extends AbstractType
{
    public function __construct(
        readonly private PlatformDetector $platformDetector,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('file', FileType::class, [
            'label' => 'league_ranking.import.file',
            'attr' => ['accept' => $this->platformDetector->acceptExtensions(ParticipantFileFormat::EXTENSIONS)],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => RankingImportFormData::class]);
    }
}
