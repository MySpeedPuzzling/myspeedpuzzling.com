<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\ExcelImportFormData;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\ParticipantFileFormat;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<ExcelImportFormData>
 */
final class ExcelImportFormType extends AbstractType
{
    public function __construct(
        readonly private PlatformDetector $platformDetector,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('file', FileType::class, [
            'label' => 'league_roster.event.upload_label',
            'required' => true,
            'multiple' => true,
            'attr' => ['accept' => $this->platformDetector->acceptExtensions(ParticipantFileFormat::EXTENSIONS)],
        ]);

        // One file posted the old way (`[file]`, not `[file][]` - scripts, the console's tests) is a list of one
        $builder->get('file')->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();

            if ($data instanceof UploadedFile) {
                $event->setData([$data]);
            }
        }, 10);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ExcelImportFormData::class,
        ]);
    }
}
