<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An offer of a whole box one of whose puzzles is kept hidden (`hide_until` ahead) is its seller's alone, whichever of its
 * puzzles that is (SecretPuzzlesOnLists, docs/features/multi-box/README.md "Offering a whole box"). **Add every new reader of
 * offers.** The hidden puzzle is asked for as the first of the offer and as another one: a reader that looks at the first
 * puzzle alone passes one of the two.
 */
final class SecretPuzzleInBoxOfferTest extends WebTestCase
{
    use BoxOfferSeeding;

    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string BUYER = PlayerFixture::PLAYER_ADMIN;

    public function testNoNumberOfOffersOnAListOfPuzzlesCountsAHiddenOne(): void
    {
        self::createClient();
        $known = $this->seedPuzzle(1000, 'Wombat Meadow');
        $hidden = $this->seedPuzzle(500, 'Numbat Lighthouse', hideUntil: self::farAhead());
        $this->seedListing(self::SELLER, $known);
        $this->seedListing(self::SELLER, $hidden);
        $this->seedBoxOffer(self::SELLER, [$known, $hidden]);
        $this->seedBoxOffer(self::SELLER, [$hidden, $known]);

        self::assertSame([$known => 1], self::getContainer()->get(GetSellSwapListItems::class)->countByPuzzleIds([$known, $hidden]));
    }

    public function testNobodyWritesAboutTheOffer(): void
    {
        $browser = self::createClient();
        $brand = $this->seedManufacturer('Quokka Puzzles');
        $known = $this->seedPuzzle(1000, 'Wombat Meadow', $brand);
        $alsoKnown = $this->seedPuzzle(1000, 'Bilby Station', $brand);
        $hidden = $this->seedPuzzle(500, 'Numbat Lighthouse', $brand, hideUntil: self::farAhead());
        $openBox = $this->seedBoxOffer(self::SELLER, [$known, $alsoKnown]);
        $hiddenFirst = $this->seedBoxOffer(self::SELLER, [$hidden, $known]);
        $hiddenSecond = $this->seedBoxOffer(self::SELLER, [$known, $hidden]);
        TestingLogin::asPlayer($browser, self::BUYER);

        $browser->request('GET', '/en/messages/new/offer/' . $openBox);
        self::assertResponseIsSuccessful();

        foreach (['the first' => $hiddenFirst, 'another' => $hiddenSecond] as $which => $offer) {
            $browser->request('GET', '/en/messages/new/offer/' . $offer);
            self::assertResponseStatusCodeSame(404, "{$which} puzzle of the box is hidden");
        }
    }

    private static function farAhead(): DateTimeImmutable
    {
        return new DateTimeImmutable('2099-01-01 00:00:00');
    }
}
