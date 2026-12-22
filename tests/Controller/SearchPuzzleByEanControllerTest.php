<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class SearchPuzzleByEanControllerTest extends WebTestCase
{
    public function testAScannedCodeIsFoundAsIs(): void
    {
        $data = self::lookup(PuzzleFixture::EAN_PUZZLE_300);

        self::assertSame([PuzzleFixture::PUZZLE_300], array_column($data['puzzles'], 'id'));
        self::assertNull($data['correctedEan']);
    }

    /**
     * Android's parity misread of EAN_PUZZLE_300 (FindPuzzlesByScannedEan): the add form selects the right puzzle
     * instead of offering to add a new one with the wrong code.
     */
    public function testAMisreadCodeFindsThePuzzleOfTheCodeOnTheBox(): void
    {
        $data = self::lookup('0045570202027');

        self::assertSame([PuzzleFixture::PUZZLE_300], array_column($data['puzzles'], 'id'));
        self::assertSame(PuzzleFixture::EAN_PUZZLE_300, $data['correctedEan']);
        self::assertSame('0045570202027', $data['ean']);
    }

    public function testTheAddFormLearnsTheBoxOfTheCode(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        [$first, $second, $day] = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03];
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true, ean = NULL, search_codes = NULL WHERE id IN (:a, :b, :c)', ['a' => $first, 'b' => $second, 'c' => $day]);
        PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), [$first, new PuzzleBoxPlace($second, 'Day 7')], 'Happy <Days>', ['4005556174904']);
        $ask = static function (string $surface) use ($browser): array {
            $browser->request('GET', '/en/puzzle-by-ean-search/4005556174904?surface=' . $surface);
            self::assertResponseIsSuccessful();

            /** @var array{puzzles: list<array{id: string, option: array{value: string}}>, boxes?: list<array{name: string, count: string, pictures: bool, puzzles: list<array{id: string, number: string, solved: bool, time: null|string}>}>} $data */
            $data = json_decode((string) $browser->getResponse()->getContent(), true);

            return $data;
        };

        self::assertSame([], $ask('report_duplicate')['puzzles'], 'only the add form asks about the box');
        $data = $ask('time_form');
        self::assertSame([$first, $second], array_column($data['puzzles'], 'id'), 'found by the code of the box alone');
        self::assertCount(1, $data['boxes'] ?? []);
        self::assertSame(['Happy <Days>', '2 puzzles', true], [$data['boxes'][0]['name'], $data['boxes'][0]['count'], $data['boxes'][0]['pictures']]);
        self::assertSame([$first, $second], array_column($data['boxes'][0]['puzzles'], 'id'));
        self::assertSame(['1', '7'], array_column($data['boxes'][0]['puzzles'], 'number'));
        self::assertSame([false, false], array_column($data['boxes'][0]['puzzles'], 'solved'), 'a guest');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $mine = $ask('time_form')['boxes'][0]['puzzles'] ?? [];
        self::assertContains(true, array_column($mine, 'solved'));

        $database->executeStatement("UPDATE puzzle SET hide_until = '2199-01-01' WHERE id = :id", ['id' => $second]);
        self::assertStringNotContainsString($second, json_encode($ask('time_form'), JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{puzzles: list<array{id: string}>, brands: list<array<mixed>>, ean: string, correctedEan: null|string}
     */
    private static function lookup(string $ean): array
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/puzzle-by-ean-search/' . $ean);
        self::assertResponseIsSuccessful();

        /** @var array{puzzles: list<array{id: string}>, brands: list<array<mixed>>, ean: string, correctedEan: null|string} $data */
        $data = json_decode((string) $browser->getResponse()->getContent(), true);

        return $data;
    }
}
