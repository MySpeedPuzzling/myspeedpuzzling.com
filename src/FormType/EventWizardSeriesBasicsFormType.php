<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\CompetitionFormData;
use SpeedPuzzling\Web\Value\FieldMark;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The event creation wizard's "Basics" of a series (W-creation-wizard-research.md §3.3, W3): the series form
 * (CompetitionFormType with `series` - no dates nor registration/results links, its editions have them) without the
 * date - "When" is the next step's rule. "When it happens" (schedule) is not asked: the dates say it.
 *
 * @extends AbstractType<CompetitionFormData>
 */
final class EventWizardSeriesBasicsFormType extends AbstractType
{
    public function getParent(): string
    {
        return CompetitionFormType::class;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // A page opened before the question was asked here: what the series has stays
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $submitted = $event->getData();

            if (is_array($submitted) && $event->getForm()->has('organizationId') && array_key_exists('organizationId', $submitted) === false) {
                $submitted['organizationId'] = $event->getForm()->get('organizationId')->getData();
                $event->setData($submitted);
            }
        });

        // A new series' id, made when the page is shown: a second submit of the same page finds the series the first one
        // created (EventWizardSeriesBasicsController, like W1's Basics)
        $builder->add('draftId', HiddenType::class, [
            'mapped' => false,
        ]);

        // "Finish later": saved like "Save & continue", then the series' page
        $builder->add('later', SubmitType::class, [
            'label' => 'event_wizard.finish_later',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'series' => true,
        ]);
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        // The help of the place says "Optional" itself, the organization starts with "None"
        foreach (['location', 'organizationId'] as $name) {
            if (isset($view[$name])) {
                $view[$name]->vars['field_mark'] = FieldMark::None->value;
            }
        }
    }
}
