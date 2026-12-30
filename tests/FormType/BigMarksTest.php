<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\FormType;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Validator\Constraints\NotNull;
use Twig\Environment;

/**
 * Choices in a form: big marks one under another (docs/design-system/forms.md "Choices").
 */
final class BigMarksTest extends KernelTestCase
{
    // The organisers' pages (events, rounds, standings, leagues, the wizards), moderators and admins keep their own looks
    private const array NOT_FOR_PLAYERS = [
        'AddCompetitionDisplayFormType',
        'AddEditionsFormType',
        'AdvancementStepFormType',
        'CompetitionDisplaySettingsFormType',
        'CompetitionFormType',
        'CompetitionRoundFormType',
        'CompetitionStandingFormType',
        'CompetitorPageSettingsFormType',
        'EventCollectionFormType',
        'EventTypesType',
        'EventWizardDatesFormType',
        'EventWizardExtrasFormType',
        'EventWizardPuzzleFormType',
        'EventWizardPuzzlesFormType',
        'EventWizardStandingRulesFormType',
        'EventWizardStructureFormType',
        'LeagueRulesFormType',
        'LeagueSettingsFormType',
        'LeagueWizardBasicsFormType',
        'LeagueWizardPlacesFormType',
        'LeagueWizardPuzzleGroupFormType',
        'LeagueWizardScoringFormType',
        'OnlineEveningFormType',
        'OnlineRoundSettingsFormType',
        'PairOrTeamQuestionFormType',
        'ParticipantClaimPolicyFormType',
        'ParticipantNamesFormType',
        'PastEventFormType',
        'RankingSettingsFormType',
        'RegistrationQuestionFormType',
        'RegistrationQuestionOptionFormType',
        'RoundPuzzleFormType',
        // Moderators and admins
        'AddCataloguePuzzleFormType',
        'ApprovePuzzleFormType',
        'CreateVouchersFormType',
        'PuzzleMergeReviewFormType',
        'PuzzleRecordFormType',
    ];

    // Groups written by hand in their templates, there with form/_choice.html.twig. A new group gets `'big_marks' => true`
    private const array BY_HAND = [
        'AddToSellSwapListFormType' => 1, // the events of an offer
        'CollectionFormType' => 4, // its kind (boxes), icon, colour, and who can see it
        'GalleryFormType' => 1, // who can see it
        'MessagingSettingsFormType' => 1, // big marks from push/_settings_macros.html.twig
        'PartnerListingFormType' => 3, // a switch, big marks, and the strengths as chips
    ];

    public function testEveryGroupOfAPlayersFormHasBigMarks(): void
    {
        $byHand = [];

        foreach (Finder::create()->files()->in(__DIR__ . '/../../src/FormType')->name('*.php')->sortByName() as $file) {
            $code = $file->getContents();
            $rest = substr_count($code, "'expanded' => true") - substr_count($code, "'big_marks' => true");

            if ($rest !== 0 && in_array($file->getBasename('.php'), self::NOT_FOR_PLAYERS, true) === false) {
                $byHand[$file->getBasename('.php')] = $rest;
            }
        }

        self::assertSame(self::BY_HAND, $byHand);
    }

    public function testEveryAnswerIsALineWithACircle(): void
    {
        $page = $this->render(['choices' => ['Solo' => 'solo', 'Pair' => 'pair'], 'expanded' => true, 'data' => 'pair', 'big_marks' => true, 'help' => 'Who solved it.']);

        self::assertSame('Kind', $page->filter('fieldset.field > legend')->text());
        self::assertSame('Who solved it.', $page->filter('#form_kind_help')->text());
        self::assertCount(0, $page->filter('.form-check'));
        self::assertSame(['Solo', 'Pair'], $page->filter('fieldset > #form_kind > .field-choice label.form-check-label')->each(static fn (Crawler $label): string => $label->text()));

        // What it sends stays Symfony's
        self::assertSame(
            [['form_kind_0', 'radio', 'form[kind]', 'solo', null, 'required'], ['form_kind_1', 'radio', 'form[kind]', 'pair', 'checked', 'required']],
            $page->filter('.field-choice > input.form-check-input')->each(static fn (Crawler $input): array => [
                $input->attr('id'), $input->attr('type'), $input->attr('name'), $input->attr('value'), $input->attr('checked'), $input->attr('required'),
            ]),
        );
        self::assertSame(['form_kind_0', 'form_kind_1'], $page->filter('.field-choice label')->each(static fn (Crawler $label): null|string => $label->attr('for')));
        self::assertCount(0, $page->filter('.field-choice .field-star'));
    }

    public function testSeveralAnswersAreLinesWithATick(): void
    {
        $page = $this->render(['choices' => ['Solo' => 'solo', 'Pair' => 'pair'], 'expanded' => true, 'multiple' => true, 'data' => ['solo'], 'big_marks' => true]);

        self::assertSame(
            [['checkbox', 'form[kind][]', 'solo', 'checked'], ['checkbox', 'form[kind][]', 'pair', null]],
            $page->filter('.field-choice > input')->each(static fn (Crawler $input): array => [$input->attr('type'), $input->attr('name'), $input->attr('value'), $input->attr('checked')]),
        );
    }

    public function testARefusedChoiceShowsItAtEveryAnswer(): void
    {
        $page = $this->render(['choices' => ['Solo' => 'solo', 'Pair' => 'pair'], 'expanded' => true, 'big_marks' => true, 'constraints' => [new NotNull(message: 'Please choose')]], []);

        self::assertCount(2, $page->filter('.field-choice > input.is-invalid'));
        self::assertSame('Please choose', $page->filter('fieldset > .invalid-feedback')->text());
    }

    public function testWithoutTheOptionItStaysAsSymfonyDrawsIt(): void
    {
        $page = $this->render(['choices' => ['Solo' => 'solo', 'Pair' => 'pair'], 'expanded' => true]);

        self::assertCount(2, $page->filter('fieldset .form-check > input.form-check-input[type="radio"] + label.form-check-label'));
        self::assertCount(0, $page->filter('.field-choice'));
    }

    /**
     * @param array<string, mixed> $options
     * @param null|array<string, mixed> $submitted
     */
    private function render(array $options, null|array $submitted = null): Crawler
    {
        self::bootKernel();
        $form = self::getContainer()->get(FormFactoryInterface::class)
            ->createNamedBuilder('form', FormType::class, null, ['csrf_protection' => false, 'translation_domain' => false])
            ->add('kind', ChoiceType::class, $options)
            ->getForm();

        if ($submitted !== null) {
            $form->submit($submitted);
        }

        $template = self::getContainer()->get(Environment::class)
            ->createTemplate("{% form_theme form 'form/fields.html.twig' %}{{ form(form) }}");

        return new Crawler($template->render(['form' => $form->createView()]));
    }
}
