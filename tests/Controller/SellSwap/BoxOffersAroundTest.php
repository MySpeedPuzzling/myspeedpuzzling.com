<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SellSwap;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AcceptConversation;
use SpeedPuzzling\Web\Message\AddPuzzlesToCollection;
use SpeedPuzzling\Web\Message\MarkListingAsReserved;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\RateTransaction;
use SpeedPuzzling\Web\Message\SendMessage;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Query\GetPlayersWithUnreadMessages;
use SpeedPuzzling\Web\Results\UnreadMessageSummary;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An offer of a whole box where it is not the page's own subject (docs/features/multi-box/README.md "Around an offer of a
 * box"): chats and their live lines, the mail about unread messages, Home, the bell, the history of sales and the ratings.
 * The offer itself: BoxOfferPagesTest; the API: SellSwapBoxOffersTest; the download: PuzzleLibraryExportBuilderTest.
 */
final class BoxOffersAroundTest extends WebTestCase
{
    use BoxOfferSeeding;

    private const string BOX = 'Bandicoot Days';
    // The same for everybody, so for nobody while one of the puzzles is not out
    private const array NOBODY_READS_IT = ['Home', 'the live line', 'the buyer, line'];
    // The hidden puzzle: its name, brand, picture and pieces (four such digits can also stand in a random id: that is not said of it)
    private const string OF_THE_HIDDEN_ONE = '/Numbat Lighthouse|Potoroo|numbat\.jpg|\b7753\b(?!-(?:[0-9a-f]{4}-){0,2}[0-9a-f]{12})/';

    private KernelBrowser $browser;
    private int $people = 0;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheBoxIsNamedAndAHiddenPuzzleInItIsNot(): void
    {
        $known = [
            $this->seedPuzzle(1000, 'Wombat Meadow', $this->seedManufacturer('Quokka Puzzles'), image: 'wombat.jpg'),
            $this->seedPuzzle(500, 'Bilby Station', $this->seedManufacturer('Numbat Games'), image: 'bilby.jpg'),
            $this->seedPuzzle(300, 'Echidna Bay', image: 'echidna.jpg'),
        ];
        $asIfNotKnown = $this->placesWith($known);

        foreach ($asIfNotKnown as $place => $source) {
            self::assertStringContainsString(self::BOX, $source, $place);
            self::assertDoesNotMatchRegularExpression('/Wombat Meadow(?!, Bilby Station)/', strip_tags($source), "{$place}: never the first puzzle in the box's place");
        }

        self::assertStringContainsString('is interested in your box', $asIfNotKnown['the seller, request']);

        foreach (['the buyer, chat', 'Home', 'the seller, history', 'the buyer, rating'] as $place) {
            self::assertStringContainsString('3 puzzles', $asIfNotKnown[$place], $place);
        }

        $hidden = fn (null|DateTimeImmutable $until, null|DateTimeImmutable $pictureUntil): string => $this->seedPuzzle(7753, 'Numbat Lighthouse', $this->seedManufacturer('Potoroo'), image: 'numbat.jpg', hideImageUntil: $pictureUntil, hideUntil: $until);
        $farAhead = new DateTimeImmutable('2099-01-01 00:00:00');
        $picture = $hidden(null, $farAhead);
        $whole = $hidden($farAhead, null);
        // Made for a round, so a secret and not only not out yet (PuzzleSecrecy)
        $this->database()->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => $whole]);

        foreach (['its picture, the first' => [$picture, ...$known], 'its picture, the last' => [...$known, $picture]] as $which => $puzzles) {
            foreach ($this->placesWith($puzzles) as $place => $source) {
                self::assertSame($asIfNotKnown[$place], $source, "{$which}, {$place}: as if nobody knew of it");
            }
        }

        // Hidden by hand (approved, in no round): the offer leaves Home and the site's lines are only words, as with one puzzle;
        // elsewhere the people who write about it read what they would if nobody knew of the hidden one
        $byHand = $hidden($farAhead, null);

        foreach (['by hand, the first' => [$byHand, ...$known], 'by hand, the last' => [...$known, $byHand]] as $which => $puzzles) {
            foreach ($this->placesWith($puzzles) as $place => $source) {
                if (in_array($place, self::NOBODY_READS_IT, true)) {
                    self::assertStringNotContainsString(self::BOX, $source, "{$which}, {$place}");
                } else {
                    self::assertSame($asIfNotKnown[$place], $source, "{$which}, {$place}");
                }
            }
        }

        foreach (['all of it, the first' => [$whole, ...$known], 'all of it, the last' => [...$known, $whole]] as $which => $puzzles) {
            foreach ($this->placesWith($puzzles) as $place => $source) {
                self::assertDoesNotMatchRegularExpression(self::OF_THE_HIDDEN_ONE, $source, "{$which}, {$place}");

                if (in_array($place, [...self::NOBODY_READS_IT, 'the buyer, chats', 'the buyer, chat', 'the buyer, mail'], true)) {
                    self::assertStringNotContainsString(self::BOX, $source, "{$which}, {$place}: the offer is its seller's alone");
                } elseif (in_array($place, ['the seller, request', 'the seller, history'], true)) {
                    self::assertSame($asIfNotKnown[$place], $source, "{$which}, {$place}");
                }
            }
        }
    }

    public function testEachPuzzleOfASoldBoxSaysThatThePriceIsForAllOfIt(): void
    {
        $seller = $this->person('Olga');
        $puzzles = [$this->seedPuzzle(1000, 'Wombat Meadow'), $this->seedPuzzle(500, 'Bilby Station')];
        $this->dispatch(new AddPuzzlesToCollection($seller, $puzzles, null));
        $offer = $this->seedBoxOffer($seller, $puzzles, self::BOX);
        $this->dispatch(new MarkPuzzleAsSoldOrSwapped($offer, $seller, 'Boris'));

        $this->as($seller);
        $prices = $this->browser->request('GET', '/en/my-data/previously-owned')->filter('[data-testid="previously-owned-price"]');
        self::assertCount(2, $prices);

        foreach ($prices->each(static fn (Crawler $price): string => $price->text()) as $price) {
            self::assertMatchesRegularExpression('/^\S*40\S* for the whole box ' . self::BOX . '$/u', $price);
        }
    }

    public function testOnceTheOfferIsGoneTheChatStillNamesTheBox(): void
    {
        $seller = $this->person('Olga');
        $buyer = $this->person('Boris');
        $offer = $this->seedBoxOffer($seller, [$this->seedPuzzle(1000, 'Wombat Meadow'), $this->seedPuzzle(500, 'Bilby Station')], self::BOX);
        $chat = $this->chatAbout($offer, $buyer, $seller);
        $this->database()->executeStatement('DELETE FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]);

        $this->as($buyer);
        $head = $this->browser->request('GET', '/en/messages/' . $chat)->filter('.conversation-context')->text();
        self::assertStringContainsString(self::BOX, $head);
        self::assertStringNotContainsString('Wombat Meadow', $head);
        self::assertStringNotContainsString('puzzles', $head);
    }

    /**
     * What each place says of the box, without what differs between any two offers
     *
     * @param non-empty-list<string> $puzzles
     * @return array<string, string>
     */
    private function placesWith(array $puzzles): array
    {
        $seller = $this->person('Olga');
        $buyer = $this->person('Boris');
        $offer = $this->seedBoxOffer($seller, $puzzles, self::BOX);
        $this->database()->executeStatement(
            "INSERT INTO feed_event (id, kind, dedupe_key, occurred_at, actor_id, participant_ids, listing_id, pieces_count, weight, facts, created_at) VALUES (:id, 'listing', :key, (SELECT added_at FROM sell_swap_list_item WHERE id = :offer), :seller, jsonb_build_array(CAST(:seller AS TEXT)), :offer, 1000, 0, '{}', '2026-01-01 12:00:00')",
            ['id' => Uuid::uuid7()->toString(), 'key' => 'listing:' . $offer, 'seller' => $seller, 'offer' => $offer],
        );
        $chat = $this->chatAbout($offer, $buyer, $seller, accept: false);
        $places = [];

        $this->as($seller);
        $places['the seller, request'] = $this->read('/en/messages?tab=requests', '[id^="request-"]');
        $places['the seller, bell'] = $this->read('/en/notifications', '.ntf-row');

        $this->dispatch(new AcceptConversation($chat, $seller));
        $live = [];
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $hub->watch(static function (Update $update) use (&$live): void {
            $live[] = $update->getData();
        });
        $this->dispatch(new SendMessage($chat, $seller, 'It is.'));
        $this->dispatch(new MarkListingAsReserved($offer, $seller, reservedForPlayerId: $buyer));
        $hub->watch(null);
        // The test's clock stands still, and the list shows the newest line
        $this->database()->executeStatement("UPDATE chat_message SET sent_at = sent_at - INTERVAL '1 minute' WHERE conversation_id = :chat AND system_message_type IS NULL", ['chat' => $chat]);
        $places['the live line'] = self::masked(implode('', array_filter($live, static fn (string $data): bool => str_contains($data, 'chat-row'))));
        $places['the buyer, mail'] = implode(', ', array_map(static fn (UnreadMessageSummary $summary): string => $summary->puzzleName ?? 'none', self::getContainer()->get(GetPlayersWithUnreadMessages::class)->getUnreadSummaryForPlayer($buyer)));

        $this->as($buyer);
        $places['the buyer, chats'] = $this->read('/en/messages', '.conversation-row');
        $places['the buyer, chat'] = $this->read('/en/messages/' . $chat, '.conversation-context');
        $places['the buyer, line'] = $this->read('/en/messages/' . $chat, '.chat-row[data-sender=""]');
        self::assertStringContainsString('Box was reserved', $places['the buyer, chats'], 'the word, also of a box that may not be named');
        self::assertStringContainsString('This box was reserved for you.', $places['the buyer, line']);
        self::assertStringContainsString('This box was reserved for you.', $places['the live line']);

        // Reserved is off Home
        $this->database()->executeStatement('UPDATE sell_swap_list_item SET reserved = false WHERE id = :id', ['id' => $offer]);
        $this->as(null);
        $places['Home'] = $this->read('/en/hub/feed?chip=market', '.hf-card-listing');

        $code = $this->database()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $buyer]);
        self::assertIsString($code);
        $this->dispatch(new MarkPuzzleAsSoldOrSwapped($offer, $seller, '#' . $code));
        $sale = $this->database()->fetchOne('SELECT id FROM sold_swapped_item WHERE seller_id = :seller', ['seller' => $seller]);
        self::assertIsString($sale);
        // The worker writes it (NotifyWhenTransactionCompleted)
        $this->database()->executeStatement(
            "INSERT INTO notification (id, type, notified_at, player_id, target_sold_swapped_item_id) VALUES (:id, 'RateYourTransaction', (SELECT sold_at FROM sold_swapped_item WHERE id = :sale), :buyer, :sale)",
            ['id' => Uuid::uuid7()->toString(), 'sale' => $sale, 'buyer' => $buyer],
        );

        $this->as($buyer);
        $places['the buyer, rating'] = $this->read('/en/rate-transaction/' . $sale, '[data-testid="offer-box-head"]');
        $places['the buyer, bell'] = $this->read('/en/notifications', '.ntf-row');
        $this->dispatch(new RateTransaction($sale, $buyer, 5));

        $this->as($seller);
        $places['the seller, history'] = $this->read('/en/sold-swapped-history/' . $seller, '[data-testid="history-table"], [data-testid="history-rows"]');
        $places['ratings'] = $this->read("/en/player/{$seller}/ratings", '.border-bottom', ['HTTP_TURBO_FRAME' => 'modal-frame']);

        return $places;
    }

    private function chatAbout(string $offer, string $buyer, string $seller, bool $accept = true): string
    {
        $this->dispatch(new StartConversation($buyer, $seller, 'Is it still there?', $offer));
        $chat = $this->database()->fetchOne('SELECT id FROM conversation WHERE sell_swap_list_item_id = :offer', ['offer' => $offer]);
        self::assertIsString($chat);

        if ($accept) {
            $this->dispatch(new AcceptConversation($chat, $seller));
        }

        return $chat;
    }

    /**
     * @param array<string, string> $server
     */
    private function read(string $url, string $selector, array $server = []): string
    {
        $parts = $this->browser->request('GET', $url, server: $server)->filter($selector);
        self::assertResponseIsSuccessful($url);
        self::assertDoesNotMatchRegularExpression(self::OF_THE_HIDDEN_ONE, (string) $this->browser->getResponse()->getContent(), $url);

        return self::masked(implode('', $parts->each(static fn (Crawler $part): string => $part->outerHtml())));
    }

    private static function masked(string $source): string
    {
        $source = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', 'ID', $source);

        return (string) preg_replace(['/name="_token" value="[^"]*"/', '/cmp\d+[0-9a-f]{6}/i', '/lb-tint-[0-9a-f]/'], ['', 'CODE', 'lb-tint'], $source);
    }

    private function person(string $name): string
    {
        return $this->seedPlayer($name, userId: 'test|around-' . ++$this->people);
    }

    private function as(null|string $viewer): void
    {
        $this->browser->restart();

        if ($viewer !== null) {
            TestingLogin::asPlayer($this->browser, $viewer);
        }
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
