<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Templates;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * templates/_seg_switch.html.twig, the only markup of "one of a few" (docs/design-system/README.md): links, buttons,
 * radio buttons and tabs with the page's own hooks, the chosen one told to screen readers, a look per platform
 */
final class SegSwitchTest extends KernelTestCase
{
    private const string ANDROID = 'Mozilla/5.0 (Linux; Android 15; Pixel 9) MySpeedPuzzling Android/1.3.1; Hotwire Native Android; Turbo Native Android; bridge-components: []';

    public function testLinksWithCountsAndHooks(): void
    {
        $switch = $this->render([
            'label' => 'Period',
            'class' => 'my-place',
            'attributes' => ['data-testid' => 'my-switch'],
            'chosen' => ['aria-current' => 'true', 'class' => ['active']],
            'option_class' => 'my-option',
            'options' => [
                ['label' => 'A & <b>', 'selected' => true, 'href' => '/en?a=1&b=2', 'count' => 1234, 'attributes' => ['data-period' => 'week']],
                ['label' => 'Month', 'selected' => false, 'href' => '/en', 'count' => 0, 'attributes' => ['rel' => null]],
            ],
        ]);

        self::assertCount(1, $switch->filter('div.seg-switch.my-place[role="group"][aria-label="Period"][data-testid="my-switch"]'));
        self::assertCount(0, $switch->filter('.seg-switch--android, .seg-switch--fit, .seg-switch--icons'));

        $chosen = $switch->filter('a.seg-switch-option.my-option.active[aria-current="true"][data-period="week"]');
        self::assertSame('A & <b> 1234', $chosen->text());
        self::assertSame('/en?a=1&b=2', $chosen->attr('href'));

        $other = $switch->filter('a.seg-switch-option.my-option:not(.active):not([aria-current]):not([rel])');
        self::assertSame('Month 0', $other->text());
    }

    public function testButtonsAndTabsSayTheirStateOnEveryOption(): void
    {
        $switch = $this->render([
            'role' => 'tablist',
            'fit' => true,
            'chosen' => ['aria-selected' => 'true', 'tabindex' => '0'],
            'other' => ['aria-selected' => 'false', 'tabindex' => '-1'],
            'options' => [
                ['label' => 'One', 'selected' => false, 'attributes' => ['role' => 'tab']],
                ['label' => 'Two', 'selected' => true, 'attributes' => ['role' => 'tab']],
                ['label' => 'Three', 'selected' => false, 'disabled' => true, 'attributes' => ['role' => 'tab']],
            ],
        ]);

        self::assertCount(1, $switch->filter('.seg-switch--fit[role="tablist"]'));
        self::assertSame('Two', $switch->filter('button[type="button"][role="tab"][aria-selected="true"][tabindex="0"]')->text());
        self::assertCount(2, $switch->filter('button[role="tab"][aria-selected="false"][tabindex="-1"]'));
        self::assertSame('Three', $switch->filter('button[disabled]')->text());
    }

    public function testASwitchOfDrawingsAloneStillSaysItsWords(): void
    {
        $switch = $this->render([
            'icons_only' => true,
            'options' => [
                ['label' => 'Curve', 'selected' => true, 'glyph' => 'clarity:bell-curve-line'],
                ['label' => 'Phone', 'selected' => false, 'glyph' => 'bi-phone'],
            ],
        ]);

        self::assertCount(1, $switch->filter('.seg-switch--icons-only button[title="Curve"] > svg[aria-hidden="true"]'));
        self::assertCount(1, $switch->filter('button[title="Phone"] > i.bi.bi-phone'));
        self::assertSame(['Curve', 'Phone'], $switch->filter('.seg-switch-word.visually-hidden')->each(static fn (Crawler $word): string => $word->text()));
    }

    public function testRadioButtonsOfAFormAndANavWithAnOptionThatLeadsNowhere(): void
    {
        $radios = $this->render([
            'options' => [
                ['label' => 'All time', 'selected' => false, 'input' => ['name' => 'period', 'id' => 'p-all', 'value' => '']],
                ['label' => 'This month', 'selected' => true, 'input' => ['name' => 'period', 'id' => 'p-month', 'value' => 'month'], 'attributes' => ['data-action' => 'x#y']],
            ],
        ]);

        self::assertCount(2, $radios->filter('input.btn-check[type="radio"][name="period"]'));
        self::assertCount(1, $radios->filter('input[checked]'));
        self::assertCount(1, $radios->filter('input#p-month[value="month"][checked][data-action="x#y"] + label.seg-switch-option[for="p-month"]'));
        self::assertCount(1, $radios->filter('input#p-all[value=""]'));

        $nav = $this->render([
            'tag' => 'nav',
            'chosen' => ['aria-current' => 'page'],
            'options' => [
                ['label' => 'Hardest', 'selected' => true, 'tag' => 'span'],
                ['label' => 'Easiest', 'selected' => false, 'href' => '/en'],
            ],
        ]);

        self::assertCount(1, $nav->filter('nav.seg-switch:not([role]) > span[aria-current="page"]'));
    }

    public function testIconsStandAboveTheWordsAndAndroidGetsItsOwnLook(): void
    {
        $switch = $this->render([
            'options' => [
                ['label' => 'Solo', 'selected' => true, 'icon' => 'one'],
                ['label' => 'Pair', 'selected' => false, 'icon' => 'pair'],
            ],
        ], self::ANDROID);

        self::assertCount(1, $switch->filter('.seg-switch--icons.seg-switch--android'));
        self::assertCount(2, $switch->filter('.seg-switch-option > .own-icon'));
        // The stylesheet colours the chosen one: a tap that no server answers moves the colour too
        self::assertCount(0, $switch->filter('.own-icon--on, .own-icon--soft'));
    }

    public function testTheSwitchOfAFormTakesTheWholeLineAndKeepsItsHooks(): void
    {
        $switch = $this->render([
            'wide' => true,
            'word_class' => 'my-word',
            'options' => [
                ['label' => 'Speed', 'selected' => true, 'icon' => 'time', 'icon_look' => 'off'],
                ['label' => 'Relax', 'selected' => false, 'icon' => 'relax', 'icon_look' => 'off'],
            ],
        ]);

        self::assertCount(1, $switch->filter('.seg-switch--wide.seg-switch--icons'));
        self::assertCount(2, $switch->filter('.seg-switch-word.my-word'));
        self::assertCount(2, $switch->filter('.own-icon--soft:not(.own-icon--on)'));
    }

    public function testGlyphsOfTheIconFontAndACountThePageUpdates(): void
    {
        $tabs = $this->render([
            'role' => 'tablist',
            'chosen' => ['class' => ['active'], 'aria-selected' => 'true'],
            'other' => ['aria-selected' => 'false'],
            'options' => [
                ['label' => 'Lent', 'selected' => true, 'glyph' => 'bi-box-arrow-up-right', 'count' => 3, 'count_id' => 'lent-count', 'attributes' => ['id' => 'lent', 'role' => 'tab']],
                ['label' => 'Borrowed', 'selected' => false, 'glyph' => 'bi-box-arrow-in-down-left', 'attributes' => ['class' => ['disabled'], 'type' => 'submit']],
            ],
        ]);

        self::assertCount(1, $tabs->filter('.seg-switch--icons[role="tablist"]'));
        self::assertCount(1, $tabs->filter('button#lent.active[role="tab"][aria-selected="true"] > i.bi.bi-box-arrow-up-right[aria-hidden="true"]'));
        self::assertSame('3', $tabs->filter('small#lent-count')->text());
        self::assertCount(1, $tabs->filter('button.seg-switch-option.disabled[type="submit"]:not([disabled])'));
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function render(array $variables, string $userAgent = ''): Crawler
    {
        self::bootKernel();
        $request = Request::create('/en', server: ['HTTP_USER_AGENT' => $userAgent]);
        $request->setLocale('en');
        self::getContainer()->get(RequestStack::class)->push($request);

        return new Crawler(self::getContainer()->get(Environment::class)->render('_seg_switch.html.twig', $variables));
    }
}
