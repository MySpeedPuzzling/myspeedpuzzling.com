<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * A switch, a tick and a circle written by hand (docs/design-system/forms.md): one look, the browser's own control inside.
 */
final class ChoiceTemplateTest extends KernelTestCase
{
    public function testACircleIsOneAnswerOfSeveralASwitchAndATickAreNot(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);

        foreach (['circle' => 'radio', 'tick' => 'checkbox', 'switch' => 'checkbox'] as $kind => $type) {
            $line = new Crawler($twig->render('form/_choice.html.twig', ['kind' => $kind, 'id' => 'how-swapped', 'name' => 'how', 'value' => 'swapped', 'words' => 'Swapped', 'help' => 'For another puzzle', 'checked' => true]));
            $input = $line->filter('.field-choice > input.form-check-input#how-swapped[name="how"][value="swapped"][checked]');

            self::assertSame($type, $input->attr('type'), $kind);
            self::assertSame($kind === 'switch' ? 'switch' : null, $input->attr('role'), $kind);
            self::assertSame('how-swapped_help', $input->attr('aria-describedby'), $kind);
            self::assertSame('Swapped', $line->filter('label[for="how-swapped"]')->text(), $kind);
        }
    }
}
