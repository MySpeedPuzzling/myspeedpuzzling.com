<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use DateTimeImmutable;
use IntlDateFormatter;
use SpeedPuzzling\Web\FormData\LeagueWizardPlaceFormData;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One place row of the league wizard's "Where and when do you play?" - the weekday names in the page's language (ICU).
 *
 * @extends AbstractType<LeagueWizardPlaceFormData>
 */
final class LeagueWizardPlaceFormType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => 'league_wizard.places.place_name',
            'required' => false,
            'attr' => ['maxlength' => LeagueWizardPlaceFormData::NAME_MAX_LENGTH, 'placeholder' => 'league_wizard.places.place_name_placeholder'],
        ]);

        $builder->add('weekday', ChoiceType::class, [
            'label' => 'league_wizard.places.weekday',
            'required' => false,
            'choices' => $this->weekdays(),
            'choice_translation_domain' => false,
            'placeholder' => 'league_wizard.places.weekday_placeholder',
        ]);

        $builder->add('startTime', TextType::class, [
            'label' => 'league_wizard.places.start_time',
            'required' => false,
            'attr' => ['type' => 'time', 'placeholder' => '18:30'],
        ]);

        // Every IANA zone, the country's own first (preferred) - a country with one zone needs no answer
        $builder->add('timezone', ChoiceType::class, [
            'label' => 'league_wizard.places.timezone',
            'required' => false,
            'choices' => LeagueWizardTimezones::choices(),
            'preferred_choices' => LeagueWizardTimezones::ofCountry(is_string($options['country']) ? $options['country'] : null),
            'choice_translation_domain' => false,
            'placeholder' => 'league_wizard.places.timezone_placeholder',
        ]);
        $builder->add('side', TextType::class, [
            'label' => 'league_wizard.places.side',
            'help' => 'league_wizard.places.side_help',
            'required' => false,
            'attr' => ['maxlength' => 60],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LeagueWizardPlaceFormData::class,
            'label' => false,
            'country' => null,
        ]);
        $resolver->setAllowedTypes('country', ['null', 'string']);
    }

    /**
     * @return array<string, int> name => ISO weekday, Monday first
     */
    private function weekdays(): array
    {
        $formatter = new IntlDateFormatter($this->translator->getLocale(), IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, 'EEEE');
        $monday = new DateTimeImmutable('2024-01-01 12:00:00 UTC');
        $days = [];

        for ($day = 1; $day <= 7; $day++) {
            $name = $formatter->format($monday->modify(sprintf('+%d days', $day - 1)));
            $days[is_string($name) ? $name : (string) $day] = $day;
        }

        return $days;
    }
}
