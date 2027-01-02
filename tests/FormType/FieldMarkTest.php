<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\FormType;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Value\FieldMark;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\Validator\Constraints\NotBlank;
use Twig\Environment;

/**
 * The star, the word "optional" and the rest of the theme form/fields.html.twig (docs/design-system/forms.md).
 */
final class FieldMarkTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * @param class-string<FormTypeInterface<mixed>> $type
     * @param array<string, mixed> $options
     */
    #[DataProvider('fields')]
    public function testAFieldWorksOutItsOwnMark(string $expected, string $type, array $options): void
    {
        // Both kinds are in the form, so it shows marks
        $form = $this->builder()
            ->add('needed', TextType::class)
            ->add('optional', TextType::class, ['required' => false])
            ->add('field', $type, $options)
            ->getForm();

        self::assertSame($expected, $form->createView()['field']->vars['field_mark']);
    }

    /**
     * @return iterable<string, array{string, class-string<FormTypeInterface<mixed>>, array<string, mixed>}>
     */
    public static function fields(): iterable
    {
        $choices = ['choices' => ['Solo' => 'solo', 'Pair' => 'pair']];

        yield 'needed text' => ['needed', TextType::class, []];
        yield 'text that may stay empty' => ['optional', TextType::class, ['required' => false]];
        yield 'the server refuses it, the type does not say so' => ['needed', TextType::class, ['required' => false, 'field_mark' => FieldMark::Needed]];
        yield 'locked' => ['none', TextType::class, ['disabled' => true]];
        yield 'hidden' => ['none', HiddenType::class, []];
        yield 'a tick that must be on' => ['needed', CheckboxType::class, []];
        yield 'a tick that may stay off' => ['none', CheckboxType::class, ['required' => false]];
        yield 'a list that starts with an answer' => ['none', ChoiceType::class, $choices];
        yield 'a list with an empty line' => ['needed', ChoiceType::class, [...$choices, 'placeholder' => 'Choose…']];
        yield 'a list that may stay empty' => ['optional', ChoiceType::class, [...$choices, 'required' => false]];
        yield 'one of a few that must be chosen' => ['needed', ChoiceType::class, [...$choices, 'expanded' => true]];
        yield 'one of a few that may stay open' => ['none', ChoiceType::class, [...$choices, 'expanded' => true, 'required' => false]];
        yield 'as many as you like' => ['none', ChoiceType::class, [...$choices, 'multiple' => true]];
    }

    public function testStarAndOptionalOnlyWhereAFormHasBoth(): void
    {
        $mixed = $this->render($this->builder()
            ->add('name', TextType::class)
            ->add('note', TextType::class, ['required' => false])
            ->getForm());

        self::assertSame('* Please fill in', $mixed->filter('.field-legend')->text());
        self::assertSame('Name*', $mixed->filter('label[for="form_name"]')->text());
        self::assertSame('true', $mixed->filter('label[for="form_name"].required .field-star')->attr('aria-hidden'));
        self::assertSame('Note optional', $mixed->filter('label[for="form_note"]:not(.required)')->text());
        // The old " * Required" of app.scss hangs on this class
        self::assertCount(0, $mixed->filter('.form-label'));

        $allNeeded = $this->render($this->builder()->add('email', EmailType::class)->add('password', TextType::class)->getForm());
        self::assertCount(0, $allNeeded->filter('.field-legend, .field-star, .field-optional'));

        $allOptional = $this->render($this->builder()
            ->add('one', TextType::class, ['required' => false])
            ->add('two', TextType::class, ['required' => false])
            ->getForm());
        self::assertSame('You can leave anything empty', $allOptional->filter('.field-legend')->text());
        self::assertCount(0, $allOptional->filter('.field-star, .field-optional'));

        // A choice that starts with an answer asks for nothing, and its answers are no fields of their own
        $answered = $this->render($this->builder()
            ->add('kind', ChoiceType::class, ['choices' => ['One' => 'one', 'Two' => 'two'], 'expanded' => true, 'field_mark' => FieldMark::None])
            ->add('one', TextType::class, ['required' => false])
            ->add('two', TextType::class, ['required' => false])
            ->getForm());
        self::assertSame('You can leave anything empty', $answered->filter('.field-legend')->text());
        self::assertCount(0, $answered->filter('.field-star, .field-optional'));

        $single = $this->render($this->builder()->add('one', TextType::class, ['required' => false])->getForm());
        self::assertCount(0, $single->filter('.field-legend, .field-optional'));
    }

    public function testAFormWithMoreFieldsWrittenByHandSaysThatItShowsMarks(): void
    {
        $form = $this->render($this->builder(['field_marks' => true])->add('name', TextType::class)->getForm());

        self::assertCount(1, $form->filter('.field-legend .field-star'));
        self::assertCount(1, $form->filter('label .field-star'));
    }

    public function testTheMarkNeverChangesWhatTheBrowserStops(): void
    {
        $form = $this->render($this->builder()
            ->add('time', TextType::class, ['required' => false, 'field_mark' => FieldMark::Needed])
            ->add('note', TextType::class, ['required' => true, 'field_mark' => FieldMark::Optional])
            ->add('day', TextType::class, ['required' => false, 'field_mark' => FieldMark::Changes])
            ->getForm());

        self::assertCount(1, $form->filter('label.required[for="form_time"] .field-star'));
        self::assertNull($form->filter('#form_time')->attr('required'));
        self::assertSame('true', $form->filter('#form_time')->attr('aria-required'));

        self::assertCount(1, $form->filter('label:not(.required)[for="form_note"] .field-optional'));
        self::assertNotNull($form->filter('#form_note')->attr('required'));

        // Both are there, a script picks one with the class
        self::assertCount(1, $form->filter('label:not(.required)[for="form_day"] .field-star'));
        self::assertCount(1, $form->filter('label:not(.required)[for="form_day"] .field-optional'));
    }

    public function testAnErrorTakesThePlaceOfTheHelp(): void
    {
        $form = $this->builder()
            ->add('name', TextType::class, ['help' => 'As on the box.', 'constraints' => [new NotBlank(message: 'Please write a name.')]])
            ->add('time', TextType::class, ['help' => 'Hours : minutes', 'help_stays' => true, 'constraints' => [new NotBlank(message: 'How long did it take?')]])
            ->add('note', TextType::class, ['required' => false, 'help' => 'Only you see it.'])
            ->getForm();
        $form->submit(['name' => '', 'time' => '', 'note' => '']);
        $page = $this->render($form);

        self::assertSame('Please write a name.', $page->filter('#form_name_error1.invalid-feedback')->text());
        self::assertCount(0, $page->filter('#form_name_help'));
        self::assertSame('form_name_error1', $page->filter('#form_name.is-invalid')->attr('aria-describedby'));
        self::assertSame('true', $page->filter('#form_name')->attr('aria-invalid'));

        self::assertSame('form_time_help form_time_error1', $page->filter('#form_time')->attr('aria-describedby'));
        self::assertSame('Hours : minutes', $page->filter('#form_time_help')->text());
        self::assertSame('form_note_help', $page->filter('#form_note')->attr('aria-describedby'));

        self::assertSame('2 things are missing. Go to the first one', $page->filter('.form-end-wrong')->text());
        self::assertSame('#form_name', $page->filter('.form-end-wrong a')->attr('href'));
        self::assertSame('[["One thing is missing.","Go there"]]', $page->filter('.form-end-wrong')->attr('data-fewer'), 'the words once one of them is there');
        // Left to the apps the tap would load the page again
        self::assertCount(1, $page->filter('.form-end-wrong a[data-turbo="false"][data-controller="jump-link"][data-action="jump-link#field"]'));
    }

    public function testASwitchAndATickAreOneLineWithTheirHelp(): void
    {
        $page = $this->render($this->builder()
            ->add('visible', CheckboxType::class, ['required' => false, 'label_attr' => ['class' => 'checkbox-switch'], 'help' => 'People see it.'])
            ->add('terms', CheckboxType::class, ['label' => 'I agree with <a href="/terms">the terms</a>', 'label_html' => true])
            ->add('note', TextType::class, ['required' => false])
            ->getForm());

        $switch = $page->filter('.field-choice--switch');
        self::assertCount(1, $switch->filter('input.form-check-input[type="checkbox"][role="switch"][name="form[visible]"][value="1"]'));
        self::assertSame('form_visible_help', $switch->filter('input')->attr('aria-describedby'));
        self::assertCount(1, $page->filter('#form_visible_help'));
        self::assertSame('Visible', $switch->filter('label.form-check-label[for="form_visible"]')->text());

        $tick = $page->filter('.field-choice:not(.field-choice--switch)');
        self::assertCount(1, $tick->filter('label.required a[href="/terms"]'));
        self::assertCount(1, $tick->filter('label .field-star'));
        self::assertNull($tick->filter('input')->attr('role'));
    }

    public function testATickOfAGroupStaysAsSymfonyDrawsIt(): void
    {
        $page = $this->render($this->builder()
            ->add('kinds', ChoiceType::class, ['choices' => ['Solo' => 'solo', 'Pair' => 'pair'], 'multiple' => true, 'expanded' => true])
            ->getForm());

        self::assertCount(2, $page->filter('fieldset .form-check > input.form-check-input + label.form-check-label'));
        self::assertSame('Kinds', $page->filter('fieldset > legend.field-label')->text());
    }

    public function testTheEndOfAForm(): void
    {
        $twig = self::getContainer()->get(Environment::class);

        $page = new Crawler($twig->render('form/_end.html.twig', [
            'main' => 'Save',
            'main_attributes' => ['data-submit-prevention-target' => 'submit'],
            'cancel' => ['href' => '/back'],
            'delete' => ['words' => 'Delete <it>', 'form' => 'delete-it'],
        ]));
        self::assertSame('submit', $page->filter('button.btn-primary[type="submit"]')->attr('data-submit-prevention-target'));
        self::assertSame('Cancel', $page->filter('a.form-end-cancel[href="/back"]')->text());
        self::assertSame('Delete <it>', $page->filter('.form-end-delete button[type="submit"][form="delete-it"]')->text());
        // Enter in a field sends the main button
        self::assertSame('Save', $page->filter('button[type="submit"]')->first()->text());

        $window = new Crawler($twig->render('form/_end.html.twig', [
            'main' => 'Save',
            'cancel' => ['attributes' => ['data-bs-dismiss' => 'modal'], 'words' => 'Keep it'],
        ]));
        self::assertSame('Keep it', $window->filter('button.form-end-cancel[type="button"][data-bs-dismiss="modal"]')->text());
        self::assertCount(0, $window->filter('.form-end-delete, .form-end-wrong, .form-end-second'));

        // Another answer is a button of its own, never in the place of Cancel, and Enter still sends the main one
        $two = new Crawler($twig->render('form/_end.html.twig', [
            'main' => 'Lend',
            'second' => ['words' => 'Borrow <it> myself', 'attributes' => ['name' => 'myself', 'value' => '1', 'formnovalidate' => true]],
        ]));
        self::assertSame(['Lend', 'Borrow <it> myself'], $two->filter('button[type="submit"]')->each(static fn (Crawler $button): string => $button->text()));
        self::assertCount(1, $two->filter('.btn-outline-secondary.form-end-second[name="myself"][value="1"][formnovalidate]'));
        self::assertCount(0, $two->filter('.form-end-cancel'));

        // A window that leads somewhere: links, and one that can only be closed
        $links = new Crawler($twig->render('form/_end.html.twig', [
            'main' => 'Become member',
            'main_href' => '/membership',
            'second' => ['words' => 'What do I get?', 'href' => '/more'],
        ]));
        self::assertSame(['/membership', '/more'], $links->filter('a.form-end-main, a.form-end-second')->each(static fn (Crawler $link): null|string => $link->attr('href')));
        self::assertCount(0, $links->filter('button'));
        $closing = new Crawler($twig->render('form/_end.html.twig', ['cancel' => ['attributes' => ['data-bs-dismiss' => 'modal'], 'words' => 'Close']]));
        self::assertSame(['Close'], $closing->filter('.btn')->each(static fn (Crawler $button): string => $button->text()));
    }

    /**
     * @param array<string, mixed> $options
     * @return FormBuilderInterface<mixed>
     */
    private function builder(array $options = []): FormBuilderInterface
    {
        return self::getContainer()->get(FormFactoryInterface::class)
            ->createBuilder(FormType::class, null, ['csrf_protection' => false, ...$options]);
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function render(FormInterface $form): Crawler
    {
        $html = self::getContainer()->get(Environment::class)->createTemplate(<<<'TWIG'
            {% form_theme form 'form/fields.html.twig' %}
            {{ include('form/_fill_in.html.twig') }}
            {{ form(form, {attr: {id: 'the-form'}}) }}
            {{ include('form/_end.html.twig', {main: 'Save', form: form}, with_context: false) }}
            TWIG)->render(['form' => $form->createView()]);

        return new Crawler($html);
    }
}
