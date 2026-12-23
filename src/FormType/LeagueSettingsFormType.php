<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\FormData\LeagueSettingsFormData;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;
use SpeedPuzzling\Web\Value\League\LeagueKind;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\LogoUpload;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's settings - option `homes` (list<LeagueHomeChoice>: the series and organizations the organiser may put it
 * in), `slug` (show the address field - the settings page; a new league gets one from its name), `rules` (the generic
 * rules form, LeagueRulesFormType - the settings page) and `category_locked` (the league has rounds, so it keeps its
 * category - LeagueCategoryLocked) and `divisions` (id => name - the rules' points per division).
 *
 * @extends AbstractType<LeagueSettingsFormData>
 */
final class LeagueSettingsFormType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<LeagueHomeChoice> $homes */
        $homes = $options['homes'];

        $builder->add('name', TextType::class, [
            'label' => 'league_manage.form.name',
            'constraints' => [...$this->required('name_required'), new Length(max: League::NAME_MAX_LENGTH)],
            'attr' => ['maxlength' => League::NAME_MAX_LENGTH],
        ]);

        if ($options['slug'] === true) {
            $builder->add('slug', TextType::class, [
                'required' => false,
                'label' => 'league_manage.form.slug',
                'help' => 'league_manage.form.slug_help',
                'attr' => ['maxlength' => 100],
            ]);
        }

        $builder->add('description', TextareaType::class, [
            'required' => false,
            'label' => 'league_manage.form.description',
            'constraints' => [new Length(max: League::DESCRIPTION_MAX_LENGTH)],
            'attr' => ['rows' => 3, 'maxlength' => League::DESCRIPTION_MAX_LENGTH],
        ]);

        $builder->add('category', EnumType::class, [
            'class' => RoundCategory::class,
            'expanded' => true,
            'label' => 'league_manage.form.category',
            'help' => $options['category_locked'] === true ? 'league_manage.form.category_locked' : null,
            'disabled' => $options['category_locked'] === true,
            'choice_label' => static fn (RoundCategory $category): string => 'league_manage.form.category_choice.' . $category->value,
            'constraints' => [
                $options['kind'] === true
                    ? new Callback(function (null|RoundCategory $category, ExecutionContextInterface $context): void {
                        $root = $context->getRoot();

                        // Only a season asks who plays
                        if ($category === null && $root instanceof FormInterface && $root->get('kind')->getData() !== LeagueKind::Rolling) {
                            $context->addViolation($this->translator->trans('league_manage.form.category_required'));
                        }
                    })
                    : new NotBlank(message: $this->translator->trans('league_manage.form.category_required')),
            ],
        ]);

        if ($options['kind'] === true) {
            $builder->add('kind', EnumType::class, [
                'class' => LeagueKind::class,
                'expanded' => true,
                'label' => 'league_ranking.kind.label',
                'choice_label' => static fn (LeagueKind $kind): string => 'league_ranking.kind.' . $kind->value,
            ]);
        }

        // Where it belongs decides who manages it - only the home's team may move it
        if ($options['home_field'] === true) {
            $builder->add('home', ChoiceType::class, [
                'label' => 'league_manage.form.home',
                'help' => 'league_manage.form.home_help',
                'choices' => array_combine(
                    array_map(static fn (LeagueHomeChoice $home): string => $home->value(), $homes),
                    array_map(static fn (LeagueHomeChoice $home): string => $home->value(), $homes),
                ),
                'choice_label' => function (string $value) use ($homes): string {
                    foreach ($homes as $home) {
                        if ($home->value() === $value) {
                            return $home->isDraft ? $this->translator->trans('league_manage.form.home_draft', ['%name%' => $home->name]) : $home->name;
                        }
                    }

                    return $value;
                },
                'group_by' => fn (string $value): string => $this->translator->trans(str_starts_with($value, LeagueHomeChoice::SERIES) ? 'league_manage.form.home_series' : 'league_manage.form.home_organizations'),
                'choice_translation_domain' => false,
                'placeholder' => 'league_manage.form.home_placeholder',
                'constraints' => $this->required('home_required'),
            ]);
        }

        if ($options['rules'] === true) {
            $builder->add('rules', LeagueRulesFormType::class, ['divisions' => $options['divisions'], 'season_word' => $options['season_word'], 'sides' => $options['sides']]);
        }

        // The league's logo, stored on its series (docs/features/leagues/README.md "Logo") - the settings page of a league
        // with a series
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
    }

    /**
     * Said of a league, or of a ranking when one is being made.
     *
     * @return list<NotBlank>
     */
    private function required(string $message): array
    {
        return [
            new NotBlank(message: $this->translator->trans('league_manage.form.' . $message), groups: [LeagueKind::Season->value]),
            new NotBlank(message: $this->translator->trans('league_ranking.form.' . $message), groups: [LeagueKind::Rolling->value]),
        ];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'validation_groups' => static function (FormInterface $form): array {
                $kind = $form->has('kind') ? $form->get('kind')->getData() : null;

                return ['Default', $kind instanceof LeagueKind ? $kind->value : LeagueKind::Season->value];
            },
            'data_class' => LeagueSettingsFormData::class,
            'homes' => [],
            'home_field' => true,
            'slug' => false,
            'rules' => false,
            'category_locked' => false,
            'kind' => false,
            // The league's divisions, id => name (the rules' points per division)
            'divisions' => [],
            // What the league calls a date of its season - the rules' labels say it (moving-divisions.md Part 4)
            'season_word' => LeagueSeasonWord::Week,
            'sides' => 0,
            'logo_field' => false,
            'remove_logo_field' => false,
        ]);
        $resolver->setAllowedTypes('season_word', LeagueSeasonWord::class);
        $resolver->setAllowedTypes('sides', 'int');
        $resolver->setAllowedTypes('divisions', 'array');
        $resolver->setAllowedTypes('logo_field', 'bool');
        $resolver->setAllowedTypes('remove_logo_field', 'bool');
        $resolver->setAllowedTypes('homes', 'array');
        $resolver->setAllowedTypes('home_field', 'bool');
        $resolver->setAllowedTypes('slug', 'bool');
        $resolver->setAllowedTypes('rules', 'bool');
        $resolver->setAllowedTypes('category_locked', 'bool');
        $resolver->setAllowedTypes('kind', 'bool');
    }
}
