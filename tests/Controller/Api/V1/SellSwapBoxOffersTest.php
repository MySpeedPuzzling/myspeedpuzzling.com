<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Api\V1;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An offer of a whole box in the public API; everything else about the two addresses: SellSwapEndpointTest.
 */
final class SellSwapBoxOffersTest extends WebTestCase
{
    use BoxOfferSeeding;

    /**
     * docs/features/multi-box/README.md "Around an offer of a box": the price is for the whole box, the puzzle fields describe
     * its first puzzle that may be shown, and a hidden one is as if nobody knew of it
     */
    public function testAnOfferOfAWholeBoxSaysSoAndNeverThatAPuzzleInItIsHidden(): void
    {
        $browser = self::createClient();
        $farAhead = new DateTimeImmutable('2099-01-01');
        $wombat = $this->seedPuzzle(1000, 'Wombat Meadow', $this->seedManufacturer('Quokka Puzzles'), image: 'wombat.jpg');
        $bilby = $this->seedPuzzle(500, 'Bilby Station');
        $picture = $this->seedPuzzle(7753, 'Numbat Lighthouse', image: 'numbat.jpg', hideImageUntil: $farAhead);
        $secret = $this->seedPuzzle(7753, 'Numbat Station', image: 'numbat.jpg', hideUntil: $farAhead);

        $asIfNotKnown = $this->answersAboutABox($browser, [$wombat, $bilby]);

        foreach ($asIfNotKnown as $who => $items) {
            self::assertCount(1, $items, $who);
            $item = $items[0];
            self::assertSame(['photos', 'box', 'statistics'], array_slice(array_keys($item), 15, 3), $who);
            self::assertSame([$wombat, 'Wombat Meadow', 'Quokka Puzzles', 1000, 40.0], [$item['puzzle_id'], $item['puzzle_name'], $item['manufacturer_name'], $item['pieces_count'], $item['price']], $who);
            self::assertIsArray($item['box'], $who);
            self::assertSame('Bandicoot Days', $item['box']['name'], $who);
            self::assertSame(['name', 'puzzles'], array_keys($item['box']), $who);
            self::assertIsArray($item['box']['puzzles'], $who);
            self::assertSame([$wombat, $bilby], array_column($item['box']['puzzles'], 'puzzle_id'), $who);
            self::assertSame(['puzzle_id', 'puzzle_name', 'manufacturer_name', 'pieces_count', 'image_url'], array_keys((array) $item['box']['puzzles'][0]), $who);
        }

        foreach ([[$picture, $wombat, $bilby], [$wombat, $bilby, $picture]] as $puzzles) {
            self::assertSame($asIfNotKnown, $this->answersAboutABox($browser, $puzzles));
        }

        foreach ([[$secret, $wombat, $bilby], [$wombat, $bilby, $secret]] as $puzzles) {
            self::assertSame(['the seller' => $asIfNotKnown['the seller'], 'somebody else' => []], $this->answersAboutABox($browser, $puzzles), 'its seller\'s alone');
        }

        self::assertSame(['the seller' => [], 'somebody else' => []], $this->answersAboutABox($browser, [$picture, $secret]), 'nothing to describe it by');
    }

    /**
     * A new seller with this one box, as they and somebody else read it, without the offer's own id and moment
     *
     * @param non-empty-list<string> $puzzles
     * @return array<string, list<array<string, mixed>>>
     */
    private function answersAboutABox(KernelBrowser $browser, array $puzzles): array
    {
        $seller = $this->seedPlayer('Olga', userId: 'test|box-' . Uuid::uuid7()->toString());
        $offer = $this->seedBoxOffer($seller, $puzzles, 'Bandicoot Days');
        $answers = [];

        foreach (['the seller' => [$seller, '/api/v1/me/sell-swap'], 'somebody else' => [PlayerFixture::PLAYER_REGULAR, '/api/v1/players/' . $seller . '/sell-swap']] as $who => [$reader, $path]) {
            $token = OAuth2TestHelper::createAccessToken($browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, $reader, ['collections:read']);
            OAuth2TestHelper::addBearerToken($browser, $token);
            $browser->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsStringIgnoringCase('numbat', (string) $browser->getResponse()->getContent(), $who);
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            self::assertIsArray($answer['items']);
            self::assertSame(count($answer['items']), $answer['count'], $who);
            /** @var list<array<string, mixed>> $items */
            $items = $answer['items'];
            $answers[$who] = array_map(static function (array $item) use ($offer): array {
                self::assertSame($offer, $item['item_id']);

                return [...$item, 'item_id' => null, 'added_at' => null];
            }, $items);
        }

        return $answers;
    }
}
