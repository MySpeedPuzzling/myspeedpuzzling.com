<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;
use SpeedPuzzling\Web\Value\ListingRequestItemStatus;
use SpeedPuzzling\Web\Value\ListingType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The one small label (docs/design-system/labels.md): the look says fact / you / new, the word and its icon say the rest.
 */
final class LabelTemplateTest extends KernelTestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->twig = self::getContainer()->get(Environment::class);
    }

    public function testTheLookSaysAFactYouOrNew(): void
    {
        $looks = [];

        foreach (['', 'waiting', 'closed', 'you', 'new', 'count', 'unread'] as $kind) {
            $looks[$kind] = $this->label(['kind' => $kind, 'label' => 'Word'])->attr('class');
        }

        self::assertSame([
            '' => 'label-pill',
            'waiting' => 'label-pill',
            'closed' => 'label-pill',
            'you' => 'label-pill label-pill--you',
            'new' => 'label-pill label-pill--new',
            'count' => 'label-count',
            'unread' => 'label-count label-count--unread',
        ], $looks);
    }

    public function testTheWordsAreEscapedAndTheAttributesKept(): void
    {
        $label = $this->label(['label' => 'Sold to <b>Jana</b>', 'class' => 'mt-1', 'attributes' => ['data-testid' => 'state', 'title' => '"quoted"']]);

        self::assertSame('Sold to <b>Jana</b>', $label->text());
        self::assertCount(0, $label->filter('b, i'));
        self::assertSame(['label-pill mt-1', 'state', '"quoted"'], [$label->attr('class'), $label->attr('data-testid'), $label->attr('title')]);
    }

    public function testEveryListingTypeAndEveryStateOfARequestHasItsWords(): void
    {
        $labels = [];

        foreach (ListingType::cases() as $type) {
            $labels['type ' . $type->value] = $this->label(['kind' => $type->value]);
        }

        foreach (BorrowRequestItemStatus::cases() as $status) {
            $labels['borrow ' . $status->value] = $this->root($this->twig->render('borrow_requests/_status_badge.html.twig', ['status' => $status]));
        }

        foreach (ListingRequestItemStatus::cases() as $status) {
            $labels['listing ' . $status->value] = $this->root($this->twig->render('listing_requests/_status_badge.html.twig', ['status' => $status]));
        }

        foreach ($labels as $name => $label) {
            self::assertStringNotContainsString('.', $label->text(), $name . ' prints its translation key');
            self::assertNotSame('', $label->text(), $name);
            // Never only a colour: a state has its icon too. "Free" has none in our set
            self::assertCount($name === 'type free' ? 0 : 1, $label->filter('i[aria-hidden="true"]'), $name);
        }

        $sold = $this->twig->render('listing_requests/_status_badge.html.twig', ['status' => ListingRequestItemStatus::Sold, 'buyer_name' => 'Jana']);
        self::assertSame('Sold to Jana', $this->root($sold)->text());
    }

    public function testEveryStatusOfAPuzzleHasItsWordsAndItsOwnIcon(): void
    {
        $icons = [];

        foreach (['solved', 'unsolved', 'collection', 'wishlist', 'ordered', 'lent', 'borrowed', 'offer', 'reserved'] as $kind) {
            $label = $this->label(['kind' => $kind]);
            self::assertStringNotContainsString('.', $label->text(), $kind . ' prints its translation key');
            self::assertNotSame('', $label->text(), $kind);
            $icons[$kind] = $label->filter('i')->outerHtml();
        }

        self::assertCount(9, array_unique($icons), 'Two statuses share an icon');
    }

    public function testAListOfThePlayersOwnKeepsItsIconInItsColour(): void
    {
        $icon = $this->label(['icon' => 'bi bi-star', 'icon_color' => '#aa3377', 'label' => 'To swap'])->filter('i');

        self::assertSame(['bi bi-star', 'color: #aa3377'], [$icon->attr('class'), $icon->attr('style')]);
        self::assertNull($this->label(['icon' => 'bi-star', 'label' => 'Word'])->filter('i')->attr('style'));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function label(array $context): Crawler
    {
        return $this->root($this->twig->render('_label.html.twig', $context));
    }

    private function root(string $html): Crawler
    {
        return (new Crawler($html))->filter('body > span');
    }
}
