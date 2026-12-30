<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Results\EventsPage\RowTag;
use SpeedPuzzling\Web\Results\EventsPage\RowTagType;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;
use SpeedPuzzling\Web\Value\EventType;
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

    public function testLiveSaysItsOwnWordsWithThePulsingDotHiddenFromAScreenReader(): void
    {
        $label = $this->label(['kind' => 'live', 'class' => 'ev-when-live']);

        self::assertSame('Live now', trim($label->text()));
        self::assertSame('label-pill ev-when-live', $label->attr('class'));
        self::assertCount(1, $label->filter('.live-dot[aria-hidden="true"]'));
    }

    public function testTheWordsAreEscapedAndTheAttributesKept(): void
    {
        $label = $this->label(['label' => 'Sold to <b>Jana</b>', 'class' => 'mt-1', 'attributes' => ['data-testid' => 'state', 'title' => '"quoted"']]);

        self::assertSame('Sold to <b>Jana</b>', $label->text());
        self::assertCount(0, $label->filter('b, i'));
        self::assertSame(['label-pill mt-1', 'state', '"quoted"'], [$label->attr('class'), $label->attr('data-testid'), $label->attr('title')]);
    }

    public function testALabelThatLeadsSomewhereIsALinkAroundIt(): void
    {
        $label = $this->label(['kind' => 'offer', 'label' => 'On marketplace', 'url' => '/en/marketplace?a=1&b=2', 'class' => 'mt-1', 'attributes' => ['data-testid' => 'offers']]);

        self::assertSame(['a', 'label-link mt-1', '/en/marketplace?a=1&b=2', 'offers'], [$label->nodeName(), $label->attr('class'), $label->attr('href'), $label->attr('data-testid')]);
        self::assertSame('On marketplace', $label->text());
        // The arrow says that it leads somewhere, the pill itself looks like every other
        self::assertCount(1, $label->filter('.label-pill > .label-link-arrow:last-child[aria-hidden="true"]'));
        self::assertSame('label-pill', $label->filter('.label-pill')->attr('class'));
    }

    /**
     * The tags of the events list (event_parts/_row_tags.html.twig): one look, and only "Going" is about you
     */
    public function testEveryTagOfAnEventIsALabelAndOnlyGoingIsCoral(): void
    {
        $tags = array_map(static fn (RowTagType $type): RowTag => new RowTag(
            $type,
            date: in_array($type, [RowTagType::RegistrationOpens, RowTagType::RunsUntil], true) ? TestClock::now() : null,
            count: in_array($type, [RowTagType::GoingCount, RowTagType::PartnerListings], true) ? 6 : null,
            text: $type === RowTagType::Eligibility ? '18+' : null,
            eventType: $type === RowTagType::EventType ? EventType::Marathon : null,
        ), RowTagType::cases());
        $rows = new Crawler($this->twig->render('event_parts/_row_tags.html.twig', ['tags' => $tags]))->filter('.ev-tags > li');
        $looks = [];

        foreach (RowTagType::cases() as $position => $type) {
            $row = $rows->eq($position);
            self::assertSame('ev-tag-' . $type->value, $row->attr('class'));
            self::assertDoesNotMatchRegularExpression('~\w\.\w|%~', $row->text(), $type->value . ' prints its key or a placeholder');
            $looks[(string) $row->filter('.label-pill')->attr('class')][] = $type;
        }

        self::assertCount(count($tags), $rows);
        self::assertSame([RowTagType::Going], $looks['label-pill label-pill--you']);
        self::assertSame(['label-pill', 'label-pill label-pill--you'], array_keys($looks));
        self::assertSame('Who can enter: 18+', $rows->filter('.ev-tag-eligibility')->text());
    }

    public function testEveryListingTypeAndEveryStateOfARequestHasItsWords(): void
    {
        $labels = [];

        foreach (ListingType::cases() as $type) {
            $labels['type ' . $type->value] = $this->label(['kind' => $type->value]);
        }

        foreach (BorrowRequestItemStatus::cases() as $status) {
            foreach (['asker' => false, 'lender' => true] as $side => $lender) {
                $labels['borrow ' . $status->value . ' ' . $side] = $this->root($this->twig->render('borrow_requests/_status_badge.html.twig', ['status' => $status, 'lender' => $lender]));
            }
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

    /**
     * A result in an online round's extra time (docs/features/online-competitions/extra-time.md): a grey fact with the
     * time icon - the results desk's JS row prints the same markup (official_results/results_desk.html.twig hands it over)
     */
    public function testAResultInTheExtraTimeIsAFactWithTheTimeIcon(): void
    {
        $label = $this->label(['kind' => 'extra_time']);

        self::assertSame('Extra time', $label->text());
        self::assertSame('label-pill', $label->attr('class'));
        self::assertCount(1, $label->filter('i.own-icon'));
    }

    /**
     * A recorded solve a host accepted (docs/features/online-competitions/venue-parts.md §7) - the desk's row prints the same
     */
    public function testSolvedOfflineIsAFactInWordsAlone(): void
    {
        $label = $this->label(['kind' => 'offline']);

        self::assertSame(['Solved offline', 'label-pill'], [$label->text(), $label->attr('class')]);
        self::assertCount(0, $label->filter('i'));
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
        return (new Crawler($html))->filter('body > *');
    }
}
