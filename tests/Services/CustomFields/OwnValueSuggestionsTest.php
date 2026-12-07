<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\CustomFields;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Psr\Log\AbstractLogger;
use SpeedPuzzling\Web\Query\GetCollectionItemCustomValues;
use SpeedPuzzling\Web\Query\GetCustomFields;
use SpeedPuzzling\Web\Results\CustomFieldOverview;
use SpeedPuzzling\Web\Services\CustomFields\OwnValueSuggestions;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StandardCustomField;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Stringable;

/**
 * Which text fields of the owner's collection puzzles are one line with suggestions (Owner tools,
 * docs/features/collections/home-collection/README.md): the ready-made short ones always; a player's own one only
 * once its earlier texts are short (at least one, none of several lines); "Private notes" never. The rendered sheet:
 * YourCopyTest, the bulk form: SetFieldOnSelectedPuzzlesTest.
 */
final class OwnValueSuggestionsTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testWhichFieldsAreOneLineAndWhatTheyOffer(): void
    {
        $scenario = $this->signedInOwner();
        $box = $scenario->field(self::OWNER, 'Box', forResults: false, forCollectionItems: true);
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $story = $scenario->field(self::OWNER, 'Story', forResults: false, forCollectionItems: true);
        $notes = $scenario->readyMade(self::OWNER, StandardCustomField::PrivateNotes);
        $where = $scenario->readyMade(self::OWNER, StandardCustomField::WhereItIs);
        $from = $scenario->readyMade(self::OWNER, StandardCustomField::BoughtFrom);

        $scenario->setItemValues($this->item($scenario, PuzzleFixture::PUZZLE_500_01), self::OWNER, [$shelf => 'Shelf B', $story => 'A gift', $notes => 'Short', $where => 'Attic']);
        $scenario->setItemValues($this->item($scenario, PuzzleFixture::PUZZLE_500_02), self::OWNER, [$shelf => 'Shelf B', $story => "From grandma\nfor Christmas", $where => 'Hall']);
        $scenario->setItemValues($this->item($scenario, PuzzleFixture::PUZZLE_1000_01), self::OWNER, [$shelf => 'Attic box', $from => "A fair\nin Brno"]);

        // Another player's texts under the owner's field ids are never the owner's suggestions
        $this->database()->executeStatement(
            'UPDATE collection_item SET custom_values = jsonb_build_object(CAST(:box AS text), CAST(:text AS text), CAST(:where AS text), CAST(:text AS text)) WHERE id = :id',
            ['box' => $box, 'where' => $where, 'text' => 'Neighbour shelf', 'id' => CollectionItemFixture::ITEM_04],
        );

        $suggestions = $this->service()->forCollectionItemFieldsOfSignedInViewer($this->fields());

        self::assertSame([
            // Used most first
            $shelf => ['Shelf B', 'Attic box'],
            $where => ['Attic', 'Hall'],
            // Ready-made and short by nature: one line, a text of several lines is no suggestion
            $from => [],
        ], $this->sortedByKeys($suggestions, [$shelf, $where, $from]));
        // A new own field, an own field with a text of several lines and "Private notes": textareas
        self::assertArrayNotHasKey($box, $suggestions);
        self::assertArrayNotHasKey($story, $suggestions);
        self::assertArrayNotHasKey($notes, $suggestions);
    }

    public function testNobodySignedInGetsNothing(): void
    {
        self::createClient();
        $scenario = new CustomFieldsScenario(self::getContainer());
        $scenario->readyMade(self::OWNER, StandardCustomField::WhereItIs);

        self::assertSame([], $this->service()->forCollectionItemFieldsOfSignedInViewer($this->fields()));
    }

    public function testWhenReadingFailsTheReadyMadeFieldsStayOneLineAndOwnFieldsKeepTheirTextarea(): void
    {
        $scenario = $this->signedInOwner();
        $shelf = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $where = $scenario->readyMade(self::OWNER, StandardCustomField::WhereItIs);
        $scenario->setItemValues($this->item($scenario, PuzzleFixture::PUZZLE_500_01), self::OWNER, [$shelf => 'Shelf B']);
        $fields = $this->fields();

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                assert(is_string($level));
                $this->levels[] = $level;
            }
        };
        // A database without the tables - the statement fails
        $failing = new OwnValueSuggestions(
            $this->retrieveLoggedUserProfile(),
            new GetCollectionItemCustomValues(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])),
            $logger,
        );

        self::assertSame([$where => []], $failing->forCollectionItemFieldsOfSignedInViewer($fields));
        self::assertSame(['warning'], $logger->levels);
    }

    private function signedInOwner(): CustomFieldsScenario
    {
        $browser = self::createClient();
        // Puts the owner's token into the token storage the services read
        TestingLogin::asPlayer($browser, self::OWNER);

        return new CustomFieldsScenario(self::getContainer());
    }

    /**
     * @return list<CustomFieldOverview>
     */
    private function fields(): array
    {
        return self::getContainer()->get(GetCustomFields::class)->usableOnCollectionItems(self::OWNER);
    }

    private function item(CustomFieldsScenario $scenario, string $puzzleId): string
    {
        $itemId = $scenario->itemId(self::OWNER, $puzzleId, CollectionFixture::COLLECTION_PUBLIC);
        self::assertIsString($itemId);

        return $itemId;
    }

    /**
     * @param array<string, list<string>> $suggestions
     * @param list<string> $order
     * @return array<string, list<string>>
     */
    private function sortedByKeys(array $suggestions, array $order): array
    {
        $sorted = [];

        foreach ($order as $key) {
            if (array_key_exists($key, $suggestions)) {
                $sorted[$key] = $suggestions[$key];
            }
        }

        return $sorted;
    }

    private function service(): OwnValueSuggestions
    {
        return self::getContainer()->get(OwnValueSuggestions::class);
    }

    private function retrieveLoggedUserProfile(): RetrieveLoggedUserProfile
    {
        return self::getContainer()->get(RetrieveLoggedUserProfile::class);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
