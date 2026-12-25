<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\FormData\LeagueWizardBasicsFormData;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;
use SpeedPuzzling\Web\Value\LogoUpload;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "What's your league called, and who plays?" (creation-wizard.md "A league"). Options: `homes` (the series and
 * organizations the player may put a league in - GetLeagueHomeChoices), `existing` (going back to the step of a league
 * that exists: its home is not asked again, and `category_locked` once it has nights - LeagueCategoryLocked), `logo_field`
 * (the league's logo, stored on its series) and `remove_logo_field` ("Use the logo of … instead").
 *
 * @extends AbstractType<LeagueWizardBasicsFormData>
 */
final class LeagueWizardBasicsFormType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly CountryChoices $countryChoices,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => 'league_wizard.basics.name',
            'help' => 'league_wizard.basics.name_help',
            'constraints' => [new NotBlank(message: 'organizer_form.name_required'), new Length(max: League::NAME_MAX_LENGTH, maxMessage: 'organizer_form.too_long')],
            'attr' => ['maxlength' => League::NAME_MAX_LENGTH, 'placeholder' => 'league_wizard.basics.name_placeholder'],
        ]);

        $builder->add('category', EnumType::class, [
            'class' => RoundCategory::class,
            'expanded' => true,
            'label' => 'league_wizard.basics.category',
            'help' => $options['category_locked'] === true ? 'league_wizard.basics.category_locked' : null,
            'disabled' => $options['category_locked'] === true,
            'choice_label' => static fn (RoundCategory $category): string => 'league_wizard.basics.category_choice.' . $category->value,
            'constraints' => [new NotBlank(message: 'league_wizard.category_required')],
        ]);

        // The league's logo, stored on its series (docs/features/leagues/README.md "Logo") - a new league's (shown for a new
        // or an existing series as its home) or a league with a series going back to this step
        if ($options['logo_field'] === true) {
            $builder->add('logo', FileType::class, [
                'label' => 'league_wizard.basics.logo',
                'required' => false,
                ...LogoUpload::fieldOptions(),
            ]);
        }

        if ($options['remove_logo_field'] === true) {
            $builder->add('removeLogo', CheckboxType::class, [
                'label' => false,
                'required' => false,
            ]);
        }

        if ($options['existing'] === true) {
            return;
        }

        /** @var list<LeagueHomeChoice> $homes */
        $homes = $options['homes'];
        $names = [LeagueWizardBasicsFormData::NEW_SERIES => $this->translator->trans('league_wizard.basics.home_new')];

        foreach ($homes as $home) {
            $names[$home->value()] = $home->name;
        }

        $builder->add('home', ChoiceType::class, [
            'label' => 'league_wizard.basics.home',
            'help' => 'league_wizard.basics.home_help',
            // The values alone: two pages of one name stay two choices
            'choices' => array_keys($names),
            'choice_label' => static fn (string $value): string => $names[$value],
            'expanded' => true,
            'choice_translation_domain' => false,
            'constraints' => [new NotBlank()],
        ]);

        $builder->add('country', ChoiceType::class, [
            'label' => 'league_wizard.basics.country',
            'help' => 'league_wizard.basics.country_help',
            'choices' => $this->countryChoices->choices(),
            'required' => false,
            'placeholder' => 'competition.form.country_placeholder',
            'autocomplete' => true,
            'choice_translation_domain' => false,
            'choice_attr' => CountryChoices::choiceAttr(...),
            'tom_select_options' => CountryChoices::TOM_SELECT_OPTIONS,
        ]);

        $builder->add('leagueId', HiddenType::class);
        $builder->add('seriesId', HiddenType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LeagueWizardBasicsFormData::class,
            'homes' => [],
            'existing' => false,
            'category_locked' => false,
            'logo_field' => false,
            'remove_logo_field' => false,
        ]);
        $resolver->setAllowedTypes('logo_field', 'bool');
        $resolver->setAllowedTypes('remove_logo_field', 'bool');
        $resolver->setAllowedTypes('homes', 'array');
        $resolver->setAllowedTypes('existing', 'bool');
        $resolver->setAllowedTypes('category_locked', 'bool');
    }
}
